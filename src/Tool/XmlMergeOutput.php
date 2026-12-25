<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Output\FilePublication;
use Archetype\Codegen\Output\OutputException;
use Archetype\Codegen\Output\PublicationPaths;
use Archetype\Util\LocalPath;

/** @internal Publishes one complete XML export and its optional report. */
final readonly class XmlMergeOutput
{
    private PublicationPaths $paths;
    private ?string $directory;
    /** @var array<string,string> File name => XML. */
    private array $files;

    /** @param array<array-key,string> $mergedXml */
    public function __construct(?string $directory, private ?string $report, array $mergedXml)
    {
        if (($directory !== null && !LocalPath::isLocal($directory)) || ($report !== null && !LocalPath::isLocal($report))) {
            throw new OutputException('Expected a local XML output path');
        }
        $this->paths = new PublicationPaths();
        $this->directory = $directory === null ? null : $this->paths->select($directory, xml: true);
        $files = [];
        if ($this->directory !== null) {
            foreach ($mergedXml as $key => $xml) {
                $safe = preg_replace('/[^A-Za-z0-9_.-]+/', '_', (string)$key);
                $files[sprintf('%04d-%s.xml', count($files), $safe)] = $xml;
            }
        }
        $this->files = $files;
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_map(fn(string $name): string => $this->directory . DIRECTORY_SEPARATOR . $name, array_keys($this->files));
    }

    public function write(XmlMergeResult $result, bool $pretty): void
    {
        $dir = $this->directory;
        if ($dir === null && $this->report === null) {
            return;
        }
        if ($dir !== null) {
            foreach ($result->inputPaths as $path) {
                $input = LocalPath::resolve($path);
                if ($input === false || LocalPath::contains($dir, $input) || LocalPath::contains($input, $dir)) {
                    throw new OutputException("Use separate XML input and output paths: {$path} and {$dir}");
                }
            }
        }

        $report = $this->report === null ? null : $this->prepareReport($this->report, $result, $pretty);
        try {
            $stage = null;
            $writes = $backups = [];
            if ($dir !== null) {
                $this->paths->ensure($dir);
                $stage = $dir . DIRECTORY_SEPARATOR . PublicationPaths::XML_STAGE;
                $this->paths->ensure($stage, temporary: true, lock: true);
                [$writes, $backups] = $this->plan($dir, $stage);
            }
            if ($report !== null) {
                // A previous XML publisher may have replaced the report before we took
                // the lock. Observe it with the XML plan, before creating missing parents.
                $target = $report['path'];
                $parent = dirname($target);
                clearstatcache(true);
                $exists = PublicationPaths::exists($target);
                $this->paths->ensure($parent);
                $this->paths->checkDirectory($parent);
                $report['previous'] = $exists ? $this->paths->hash($target) : null;
            }
            $retained = (new FilePublication($this->paths))->publish($stage, $writes, $backups, $report);
        } catch (\Throwable $failure) {
            $this->paths->abort($failure);
        }
        $this->paths->finish($retained);
    }

    /** @return array{array<string,string>,array<string,array{string,string}>} */
    private function plan(string $dir, string $stage): array
    {
        $previous = $this->verifiedFiles($dir);
        $contents = $this->files;
        $next = array_map(static fn(string $xml): string => hash('sha256', $xml), $this->files);
        $contents[PublicationPaths::XML_MANIFEST] = self::manifest($next);
        $next[PublicationPaths::XML_MANIFEST] = hash('sha256', $contents[PublicationPaths::XML_MANIFEST]);
        $writes = $backups = [];
        foreach (array_diff_assoc($next, $previous) as $name => $_) {
            $writes[$dir . DIRECTORY_SEPARATOR . $name] = $contents[$name];
        }
        foreach (array_diff_assoc($previous, $next) as $name => $hash) {
            $backup = $stage . DIRECTORY_SEPARATOR . 'old-' . count($backups);
            $backups[$dir . DIRECTORY_SEPARATOR . $name] = [$backup, $hash];
        }
        return [$writes, $backups];
    }

    /** @return array{path:string,contents:string} */
    private function prepareReport(string $path, XmlMergeResult $result, bool $pretty): array
    {
        $path = str_replace('/', DIRECTORY_SEPARATOR, $path);
        PublicationPaths::checkDestination($path);
        $parent = $this->paths->select(dirname($path), xml: true);
        $target = rtrim($parent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path);
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xml'
            || is_link($target) || in_array(LocalPath::resolve($target), $result->files, true)
        ) {
            throw new OutputException("Unsafe XML merge report path: {$path}");
        }
        if (($this->directory !== null && LocalPath::contains($target, $this->directory))
            || str_ends_with($path, DIRECTORY_SEPARATOR) || in_array(basename($path), ['.', '..'], true)
            || (file_exists($target) && !is_file($target))) {
            throw new OutputException("Expected a report file: {$path}", io: true);
        }
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0);
        return [
            'path' => $target,
            'contents' => json_encode($result->toReportArray(), $flags | JSON_THROW_ON_ERROR),
        ];
    }

    /** @param array<string,string> $hashes */
    private static function manifest(array $hashes): string
    {
        ksort($hashes, SORT_STRING);
        return json_encode($hashes, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    }

    /** @return array<string,string> File name => verified SHA-256. */
    private function verifiedFiles(string $dir): array
    {
        $manifest = $dir . DIRECTORY_SEPARATOR . PublicationPaths::XML_MANIFEST;
        $paths = self::xmlPaths($dir);
        if (!is_link($manifest) && !file_exists($manifest)) {
            if ($paths === []) {
                return [];
            }
            throw new OutputException("Unmanaged XML file, use a clean output directory: {$paths[0]}");
        }

        // Reconstruct the manifest from disk. JSON is never a source of paths for writes or deletions.
        $files = [];
        foreach ($paths as $path) {
            $name = basename($path);
            if (preg_match('/^\d{4,}-[A-Za-z0-9_.-]+\.xml\z/', $name) !== 1) {
                throw new OutputException("Unmanaged XML file: {$path}");
            }
            $files[$name] = $this->paths->hash($path);
        }
        $expected = self::manifest($files);
        $this->paths->file($manifest);
        $actual = LocalPath::read($manifest, strlen($expected) + 1);
        if ($files !== [] && $actual === $expected) {
            $files[PublicationPaths::XML_MANIFEST] = hash('sha256', $actual);
            return $files;
        }

        // Decode only to identify an edited file in the diagnostic.
        $recorded = json_decode((string)$actual, true, 3);
        if (is_array($recorded)) {
            foreach ($files as $name => $hash) {
                if (($recorded[$name] ?? null) !== $hash) {
                    $path = $dir . DIRECTORY_SEPARATOR . $name;
                    throw new OutputException("Unmanaged or modified XML file: {$path} (manifest: {$manifest})");
                }
            }
        }
        throw new OutputException("Invalid or incomplete XML export manifest: {$manifest}");
    }

    /** @return list<string> */
    private static function xmlPaths(string $dir): array
    {
        $paths = [];
        try {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            foreach ($entries as $entry) {
                if (strtolower($entry->getExtension()) !== 'xml') {
                    continue;
                }
                $path = $entry->getPathname();
                if ($entries->getDepth() !== 0 || !$entry->isFile() || $entry->isLink()) {
                    throw new OutputException("Unexpected XML export path: {$path}");
                }
                $paths[] = $path;
            }
        } catch (\UnexpectedValueException $error) {
            throw new OutputException("Cannot inspect XML export in {$dir}: " . $error->getMessage(), io: true);
        }
        sort($paths, SORT_STRING);
        return $paths;
    }
}
