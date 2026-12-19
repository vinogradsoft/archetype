<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

/** @internal The same filesystem snapshot drives preview and publication. */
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

    /** @param array<string,string> $files */
    public static function prepare(OutputDirectory $directory, array $files): self
    {
        $managed = $directory->managed;
        if (!$managed && OutputDirectory::exists($directory->manifest)) {
            throw new OutputException("Use --managed with the complete set of inputs for {$directory->root}");
        }
        $directory->checkDestinations($files);
        $previous = $managed ? GenerationManifest::verify($directory) : [];
        $changes = $managed ? [] : null;
        $paths = $writes = $backups = $hashes = [];
        foreach ($files as $relative => $contents) {
            $path = $directory->path($relative);
            $paths[] = $path;
            $old = $previous[$relative] ?? null;
            if ($old === null && OutputDirectory::exists($path)) {
                if ($managed) {
                    throw new OutputException("Unexpected managed path: {$path}");
                }
                $old = OutputDirectory::hash($path);
            }
            $hash = hash('sha256', $contents);
            if ($managed) {
                $hashes[$relative] = $hash;
                $changes[$path] = $old === null ? 'create' : ($hash === $old ? 'keep' : 'update');
            }
            if ($hash !== $old) {
                $writes[$path] = $contents;
                if ($old !== null) {
                    $backups[$path] = $old;
                }
            }
        }
        if ($changes !== null) {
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
        }
        return new self($paths, $changes, $writes, $backups);
    }
}
