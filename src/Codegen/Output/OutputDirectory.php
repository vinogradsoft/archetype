<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Util\LocalPath;

/** @internal Filesystem checks shared by the dry run and publication. */
final readonly class OutputDirectory
{
    public PublicationPaths $paths;
    public string $root;
    public string $stage;
    public string $manifest;
    public bool $managed;

    /** @param list<string>|null $managedInputs null for additive writes */
    public function __construct(string $directory, ?array $managedInputs = null)
    {
        $this->paths = new PublicationPaths();
        $this->managed = $managedInputs !== null;
        $this->root = LocalPath::directoryEntry($directory);
        $resolved = $this->resolveDirectory($directory);
        $this->stage = $this->path(PublicationPaths::CODEGEN_STAGE);
        $this->manifest = $this->path(PublicationPaths::CODEGEN_MANIFEST);
        if (PublicationPaths::exists($this->stage)) {
            throw new OutputException("Active or unfinished codegen publication: {$this->stage}", io: true);
        }
        if ($managedInputs !== null) {
            foreach ($managedInputs as $input) {
                $source = LocalPath::resolve($input);
                if ($source === false || LocalPath::contains($source, $resolved) || LocalPath::contains($resolved, $source)) {
                    throw new OutputException("Managed --out must be separate from --in: {$input}");
                }
            }
        }
    }

    public function path(string $relative): string
    {
        return $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /** @param array<string,string> $files Normalized relative paths from GeneratedFiles. */
    public function checkDestinations(array $files): void
    {
        $names = array_change_key_case($files);
        $checked = [];
        foreach ($files as $relative => $_) {
            $parent = '';
            $parts = explode('/', $relative);
            PublicationPaths::checkDestination($relative);
            array_pop($parts);
            foreach ($parts as $part) {
                $parent = $parent === '' ? $part : $parent . '/' . $part;
                if (isset($checked[$parent])) {
                    continue;
                }
                $dir = $this->path($parent);
                if (isset($names[strtolower($parent)]) || is_link($dir) || (file_exists($dir) && !is_dir($dir))
                    || PublicationPaths::exists($dir . DIRECTORY_SEPARATOR . PublicationPaths::CODEGEN_MANIFEST)
                    || PublicationPaths::exists($dir . DIRECTORY_SEPARATOR . PublicationPaths::CODEGEN_STAGE)
                ) {
                    throw new OutputException("Unsafe output subdirectory: {$dir}");
                }
                if (is_dir($dir)) {
                    $this->paths->observe($dir);
                }
                $checked[$parent] = true;
            }
        }
    }

    /** Canonicalize the existing prefix without creating anything during a dry run. */
    private function resolveDirectory(string $directory): string
    {
        $root = $this->paths->select($directory);
        if ($root === '' || dirname($root) === $root) {
            throw new OutputException("Unsafe codegen output directory: {$this->root}");
        }
        for ($parent = dirname($root); $parent !== dirname($parent); $parent = dirname($parent)) {
            if (PublicationPaths::exists($parent . DIRECTORY_SEPARATOR . PublicationPaths::CODEGEN_MANIFEST)
                || PublicationPaths::exists($parent . DIRECTORY_SEPARATOR . PublicationPaths::CODEGEN_STAGE)
            ) {
                throw new OutputException("Output inside another codegen publication: {$parent}");
            }
        }
        return $root;
    }
}
