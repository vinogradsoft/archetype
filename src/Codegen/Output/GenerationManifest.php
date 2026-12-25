<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

use Archetype\Util\LocalPath;

/** @internal A manifest only attests to the files found on disk. It never supplies paths to delete. */
final class GenerationManifest
{
    /** @param array<string,string> $hashes Relative paths with SHA-256 digests. */
    public static function encode(array $hashes): string
    {
        ksort($hashes, SORT_STRING);
        return json_encode(
            ['format' => 'archetype.codegen/1', 'files' => $hashes],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        ) . "\n";
    }

    /** @return array<string,string> Verified files, excluding the manifest. */
    public static function verify(OutputDirectory $directory): array
    {
        $root = $directory->root;
        if (!is_dir($root)) {
            return [];
        }
        $manifest = $directory->manifest;
        $owned = PublicationPaths::exists($manifest);
        $hashes = [];
        self::scan($directory, '', $owned, $hashes);
        if (!$owned) {
            return [];
        }
        $digest = $directory->paths->hash($manifest);
        if ($hashes !== [] && $digest === hash('sha256', self::encode($hashes))) {
            return $hashes;
        }

        // Decoding is only useful for diagnostics. Do not load arbitrarily large, invalid manifests.
        $json = LocalPath::read($manifest, 4 * 1024 * 1024);
        $recorded = json_decode((string)$json, true, 4)['files'] ?? null;
        if (is_array($recorded)) {
            foreach ($hashes as $name => $hash) {
                if (($recorded[$name] ?? null) !== $hash) {
                    throw new OutputException("Unmanaged or modified generated file: {$name} (manifest: {$manifest})");
                }
            }
            $missing = array_key_first(array_diff_key($recorded, $hashes));
            if ($missing !== null) {
                throw new OutputException("Missing generated file: {$missing} (manifest: {$manifest})");
            }
        }
        throw new OutputException("Invalid codegen manifest: {$manifest}");
    }

    /** @param array<string,string> $hashes */
    private static function scan(OutputDirectory $directory, string $prefix, bool $owned, array &$hashes): void
    {
        $dir = $directory->path($prefix);
        $entries = @scandir($dir);
        if ($entries === false) {
            throw new OutputException("Cannot inspect managed output directory: {$dir}", io: true);
        }
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..'
                || ($prefix === '' && ($name === PublicationPaths::CODEGEN_MANIFEST || $name === PublicationPaths::CODEGEN_STAGE))
            ) {
                continue;
            }
            if (!$owned) {
                throw new OutputException("Use an empty directory for the first managed build: {$dir}");
            }
            if (str_contains($name, '\\') || preg_match('//u', $name) !== 1) {
                throw new OutputException("Invalid generated file name in {$dir}");
            }
            $relative = $prefix . $name;
            $path = $directory->path($relative);
            if (is_link($path)) {
                throw new OutputException("Linked path in managed output: {$path}");
            }
            if (is_dir($path)) {
                $directory->paths->observe($path);
                self::scan($directory, $relative . '/', true, $hashes);
            } elseif (str_ends_with(strtolower($name), '.php')) {
                $hashes[$relative] = $directory->paths->hash($path);
            } else {
                throw new OutputException("Unexpected file in managed output: {$path}");
            }
        }
    }
}
