<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Output\FilePublication;
use Archetype\Codegen\Output\OutputDirectory;
use Archetype\Util\LocalPath;

/** @internal Publishes one complete XML export and its optional report. */
final readonly class XmlMergeOutput
{
    private const string MANIFEST = '.archetype-xml-merge.json';
    private const string STAGING = '.archetype-xml-merge.tmp';

    private ?string $directory;
    /** @var array<string,string> File name => XML. */
    private array $files;

    /** @param array<array-key,string> $mergedXml */
    public function __construct(?string $directory, private ?string $report, array $mergedXml)
    {
        if (($directory !== null && !LocalPath::isLocal($directory)) || ($report !== null && !LocalPath::isLocal($report))) {
            throw new ToolException('Expected a local XML output path', ToolException::EXIT_INVALID_INPUT);
        }
        $this->directory = $directory === null ? null : self::directory($directory);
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
        $report = $this->report === null ? null : $this->reportJson($this->report, $result, $pretty);
        if ($dir === null) {
            $this->publish([], [], $report);
            return;
        }

        $outRoot = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        foreach ($result->inputPaths as $path) {
            $input = LocalPath::resolve($path);
            if ($input === false || LocalPath::contains($dir, $input) || LocalPath::contains($input, $dir)) {
                throw new ToolException("Use separate XML input and output paths: {$path} and {$dir}", ToolException::EXIT_INVALID_INPUT);
            }
        }

        // Only one writer can verify and replace this directory's previous export at a time.
        $stage = $outRoot . self::STAGING;
        if (!@mkdir($stage, 0700)) {
            throw new ToolException("Cannot start XML export, check for an unfinished export: {$stage}", ToolException::EXIT_IO);
        }
        $complete = false;
        try {
            $previous = self::verifiedFiles($dir);
            $contents = $this->files;
            $next = array_map(static fn(string $xml): string => hash('sha256', $xml), $this->files);
            $contents[self::MANIFEST] = self::manifest($next);
            $next[self::MANIFEST] = hash('sha256', $contents[self::MANIFEST]);

            $remove = array_diff_assoc($previous, $next);
            $writes = array_intersect_key($contents, array_diff_assoc($next, $previous));
            $this->publish($writes, $remove, $report);
            $complete = true;
        } finally {
            if (!OutputDirectory::removeIfEmpty($stage) && $complete) {
                throw new ToolException("Published files but could not remove staging directory: {$stage}", ToolException::EXIT_IO);
            }
        }
    }

    private static function directory(string $path): string
    {
        clearstatcache(true);
        if (is_link(LocalPath::directoryEntry($path))) {
            throw new ToolException("Refusing a linked XML export directory: {$path}", ToolException::EXIT_INVALID_INPUT);
        }
        if (!is_dir($path) && !@mkdir($path, 0775, true) && !is_dir($path)) {
            throw new ToolException("Cannot create XML merge directory: {$path}", ToolException::EXIT_IO);
        }
        $dir = LocalPath::resolve($path);
        if ($dir === false) {
            throw new ToolException("Cannot resolve XML merge directory: {$path}", ToolException::EXIT_IO);
        }
        return $dir;
    }

    private function reportJson(string $path, XmlMergeResult $result, bool $pretty): string
    {
        $parts = explode(DIRECTORY_SEPARATOR, strtolower($path));
        if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xml'
            || array_intersect($parts, [self::MANIFEST, self::STAGING]) !== []
            || is_link($path) || (is_file($path) && !OutputDirectory::isRegularFile($path))
            || in_array(LocalPath::resolve($path), $result->files, true)
        ) {
            throw new ToolException("Unsafe XML merge report path: {$path}", ToolException::EXIT_INVALID_INPUT);
        }
        if (file_exists($path) && !is_file($path)) {
            throw new ToolException("Expected a report file: {$path}", ToolException::EXIT_IO);
        }
        self::directory(dirname($path));
        $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0);
        return json_encode($result->toReportArray(), $flags | JSON_THROW_ON_ERROR);
    }

    /** @param array<string,string> $hashes */
    private static function manifest(array $hashes): string
    {
        ksort($hashes, SORT_STRING);
        return json_encode($hashes, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    }

    /** @return array<string,string> File name => verified SHA-256. */
    private static function verifiedFiles(string $dir): array
    {
        $manifest = $dir . DIRECTORY_SEPARATOR . self::MANIFEST;
        $paths = self::xmlPaths($dir);
        if (!is_link($manifest) && !file_exists($manifest)) {
            if ($paths === []) {
                return [];
            }
            throw new ToolException("Unmanaged XML file, use a clean output directory: {$paths[0]}", ToolException::EXIT_INVALID_INPUT);
        }

        // Reconstruct the manifest from disk. JSON is never a source of paths for writes or deletions.
        $files = [];
        foreach ($paths as $path) {
            $name = basename($path);
            if (preg_match('/^\d{4,}-[A-Za-z0-9_.-]+\.xml\z/', $name) !== 1) {
                throw new ToolException("Unmanaged XML file: {$path}", ToolException::EXIT_INVALID_INPUT);
            }
            $files[$name] = OutputDirectory::hash($path);
        }
        $expected = self::manifest($files);
        $actual = OutputDirectory::isRegularFile($manifest)
            ? LocalPath::read($manifest, strlen($expected) + 1)
            : false;
        if ($files !== [] && $actual === $expected) {
            $files[self::MANIFEST] = hash('sha256', $actual);
            return $files;
        }

        // Decode only to identify an edited file in the diagnostic.
        $recorded = json_decode((string)$actual, true, 3);
        if (is_array($recorded)) {
            foreach ($files as $name => $hash) {
                if (($recorded[$name] ?? null) !== $hash) {
                    $path = $dir . DIRECTORY_SEPARATOR . $name;
                    throw new ToolException("Unmanaged or modified XML file: {$path} (manifest: {$manifest})", ToolException::EXIT_INVALID_INPUT);
                }
            }
        }
        throw new ToolException("Invalid or incomplete XML export manifest: {$manifest}", ToolException::EXIT_INVALID_INPUT);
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
                if ($entries->getDepth() !== 0 || !OutputDirectory::isRegularFile($path)) {
                    throw new ToolException("Unexpected XML export path: {$path}", ToolException::EXIT_INVALID_INPUT);
                }
                $paths[] = $path;
            }
        } catch (\UnexpectedValueException $error) {
            throw new ToolException("Cannot inspect XML export in {$dir}: " . $error->getMessage(), ToolException::EXIT_IO);
        }
        sort($paths, SORT_STRING);
        return $paths;
    }

    /**
     * Stage all writes before replacing verified files. Publish the report last, on its own filesystem.
     * @param array<string,string> $writes File name => new contents.
     * @param array<string,string> $remove File name => previous SHA-256, including replacements.
     */
    private function publish(array $writes, array $remove, ?string $report): void
    {
        $root = $this->directory . DIRECTORY_SEPARATOR;
        $stage = $root . self::STAGING;
        $files = $backups = [];
        foreach ($writes as $name => $contents) {
            $files[$root . $name] = $contents;
        }
        foreach ($remove as $name => $hash) {
            $backup = $stage . DIRECTORY_SEPARATOR . 'old-' . count($backups);
            $backups[$root . $name] = [$backup, $hash];
        }
        $last = null;
        if ($report !== null && $this->report !== null) {
            $last = [
                'path' => $this->report,
                'tmp' => dirname($this->report) . DIRECTORY_SEPARATOR . '.archetype-report-' . bin2hex(random_bytes(10)),
                'contents' => $report,
            ];
        }
        FilePublication::publish($stage, $files, $backups, $last);
    }
}
