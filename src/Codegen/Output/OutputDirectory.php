<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Util\LocalPath;

/** @internal Filesystem checks shared by the dry run and publication. */
final readonly class OutputDirectory
{
    public const string MANIFEST = '.archetype-codegen.json';
    public const string STAGING = '.archetype-codegen.tmp';

    public string $root;
    public string $stage;
    public string $manifest;
    public bool $managed;

    /** @param list<string>|null $managedInputs null for additive writes */
    public function __construct(string $directory, ?array $managedInputs = null)
    {
        clearstatcache(true);
        $this->managed = $managedInputs !== null;
        $root = rtrim($directory, DIRECTORY_SEPARATOR);
        while (str_ends_with($root, DIRECTORY_SEPARATOR . '.')) {
            $root = rtrim(substr($root, 0, -2), DIRECTORY_SEPARATOR);
        }
        $this->root = $root;
        if ($this->root === '' || !LocalPath::isLocal($directory) || str_contains($directory, '://')
            || is_link($this->root)
        ) {
            throw new OutputException("Unsafe codegen output directory: {$directory}");
        }
        $this->stage = $this->path(self::STAGING);
        $this->manifest = $this->path(self::MANIFEST);
        if (self::exists($this->stage)) {
            throw new OutputException("Active or unfinished codegen publication: {$this->stage}", io: true);
        }
        $resolved = $this->resolveDirectory();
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

    public static function exists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    public static function removeIfEmpty(string $path): bool
    {
        try {
            return @rmdir($path);
        } catch (\Throwable) {
            // An error handler may throw for a nonempty backup directory during rollback.
            return false;
        }
    }

    public static function isRegularFile(string $path): bool
    {
        $stat = @lstat($path);
        return $stat !== false && $stat['nlink'] === 1 && !is_link($path) && is_file($path);
    }

    public static function checkFile(string $path): void
    {
        if (!self::isRegularFile($path)) {
            throw new OutputException("Expected a regular, unlinked output file: {$path}");
        }
        if (!is_readable($path)) {
            throw new OutputException("Cannot read output file: {$path}", io: true);
        }
    }

    public static function hash(string $path): string
    {
        self::checkFile($path);
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new OutputException("Cannot read output file: {$path}", io: true);
        }
        return $hash;
    }

    /** @param array<string,string> $files Normalized relative paths from GeneratedFiles. */
    public function checkDestinations(array $files): void
    {
        $names = array_change_key_case($files);
        $checked = [];
        foreach ($files as $relative => $_) {
            $parent = '';
            $parts = explode('/', $relative);
            $first = strtolower($parts[0]);
            if ($first === self::MANIFEST || $first === self::STAGING) {
                throw new OutputException("Reserved codegen path: {$relative}");
            }
            array_pop($parts);
            foreach ($parts as $part) {
                $parent = $parent === '' ? $part : $parent . '/' . $part;
                if (isset($checked[$parent])) {
                    continue;
                }
                $dir = $this->path($parent);
                if (isset($names[strtolower($parent)]) || is_link($dir) || (file_exists($dir) && !is_dir($dir))
                    || self::exists($dir . DIRECTORY_SEPARATOR . self::MANIFEST)
                    || self::exists($dir . DIRECTORY_SEPARATOR . self::STAGING)
                ) {
                    throw new OutputException("Unsafe output subdirectory: {$dir}");
                }
                $checked[$parent] = true;
            }
        }
    }

    /** Canonicalize the existing prefix without creating anything during a dry run. */
    private function resolveDirectory(): string
    {
        $dir = $this->root;
        $suffix = '';
        while (!self::exists($dir)) {
            $part = basename($dir);
            if ($part === '..' || $part === '.' || $part === '' || dirname($dir) === $dir) {
                throw new OutputException("Ambiguous output directory: {$dir}");
            }
            $suffix = DIRECTORY_SEPARATOR . $part . $suffix;
            $dir = dirname($dir);
        }
        $resolved = LocalPath::resolve($dir);
        if ($resolved === false || !is_dir($dir)) {
            throw new OutputException("Expected an output directory: {$dir}");
        }
        $root = rtrim($resolved, DIRECTORY_SEPARATOR) . $suffix;
        if ($root === '' || dirname($root) === $root) {
            throw new OutputException("Unsafe codegen output directory: {$dir}");
        }
        for ($parent = dirname($root); $parent !== dirname($parent); $parent = dirname($parent)) {
            if (self::exists($parent . DIRECTORY_SEPARATOR . self::MANIFEST)
                || self::exists($parent . DIRECTORY_SEPARATOR . self::STAGING)
            ) {
                throw new OutputException("Output inside another codegen publication: {$parent}");
            }
        }
        return $root;
    }
}
