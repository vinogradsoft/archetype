<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Util\LocalPath;

/** The same filesystem snapshot drives preview and publication. */
final readonly class GenerationPlan
{
    /**
     * @param list<string> $paths All generated paths in emission order, including unchanged files.
     * @param array<string,string>|null $changes Sorted paths and actions in managed mode.
     * @param array<string,string> $writes Target path => contents, manifest last.
     * @param array<string,string> $backups Target path => previous SHA-256, including replacements.
     */
    private function __construct(
        public array $paths,
        public ?array $changes,
        public array $writes,
        public array $backups,
    ) {
    }

    /**
     * @internal
     * @param array<string,string> $files
     */
    public static function prepare(OutputDirectory $directory, array $files, bool $preview = false): self
    {
        if (!$directory->managed && PublicationPaths::exists($directory->manifest)) {
            throw new OutputException("Use --managed with the complete set of inputs for {$directory->root}");
        }
        $directory->checkDestinations($files);
        if (!$directory->managed) {
            return self::additive($directory, $files, $preview);
        }

        $previous = GenerationManifest::verify($directory);
        $paths = $changes = $writes = $backups = $hashes = [];
        foreach ($files as $relative => $contents) {
            $path = $directory->path($relative);
            $paths[] = $path;
            $old = $previous[$relative] ?? null;
            if ($old === null && PublicationPaths::exists($path)) {
                throw new OutputException("Unexpected managed path: {$path}");
            }
            $hash = $hashes[$relative] = hash('sha256', $contents);
            $changes[$path] = $old === null ? 'create' : ($hash === $old ? 'keep' : 'update');
            if ($hash !== $old) {
                $writes[$path] = $contents;
                if ($old !== null) {
                    $backups[$path] = $old;
                }
            }
        }
        foreach (array_diff_key($previous, $hashes) as $relative => $hash) {
            $path = $directory->path($relative);
            $backups[$path] = $hash;
            $changes[$path] = 'remove';
        }
        ksort($changes, SORT_STRING);
        if ($writes !== [] || $backups !== []) {
            if ($previous !== []) {
                $backups[$directory->manifest] = hash('sha256', GenerationManifest::encode($previous));
            }
            $writes[$directory->manifest] = GenerationManifest::encode($hashes);
        }
        return new self($paths, $changes, $writes, $backups);
    }

    /** @param array<string,string> $files */
    private static function additive(OutputDirectory $directory, array $files, bool $preview): self
    {
        $paths = $writes = $backups = [];
        foreach ($files as $relative => $contents) {
            $path = $directory->path($relative);
            $paths[] = $path;
            if (PublicationPaths::exists($path)) {
                $directory->paths->file($path);
                if (!is_readable($path)) {
                    throw new OutputException("Cannot read output file: {$path}", io: true);
                }
                // A plain preview only lists paths. For writes, compare at most one generated file's
                // size plus a byte, so an unrelated large file cannot exhaust the compiler's memory.
                if ($preview || LocalPath::read($path, strlen($contents) + 1) === $contents) {
                    continue;
                }
                $backups[$path] = $directory->paths->hash($path);
            }
            if (!$preview) {
                $writes[$path] = $contents;
            }
        }
        return new self($paths, null, $writes, $backups);
    }
}
