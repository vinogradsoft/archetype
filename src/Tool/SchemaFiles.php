<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Util\LocalPath;

/** @internal Snapshots, migration plans and apply reports are local files. */
final class SchemaFiles
{
    private const int DEFAULT_MAX_JSON_BYTES = 52_428_800;

    /**
     * Read at most one byte past the limit. Snapshots and plans have different decoders.
     * @param 'snapshot'|'plan' $kind
     */
    public static function readJson(string $path, string $kind): string
    {
        $raw = trim((string)getenv('ARCHETYPE_SCHEMA_MAX_JSON_BYTES'));
        $limit = preg_match('/^\d+$/D', $raw) === 1 && (int)$raw > 0 ? (int)$raw : self::DEFAULT_MAX_JSON_BYTES;
        $json = LocalPath::read($path, min($limit, PHP_INT_MAX - 1) + 1);
        if ($json === false) {
            $label = $kind === 'plan' ? 'plan file' : 'snapshot';
            throw new ToolException("Failed to read {$label}: {$path}", ToolException::EXIT_IO);
        }
        if (strlen($json) > $limit) {
            throw new ToolException(
                ucfirst($kind) . " JSON is too large (> {$limit} bytes): {$path} (set ARCHETYPE_SCHEMA_MAX_JSON_BYTES to override)",
                ToolException::EXIT_INVALID_INPUT
            );
        }
        return $json;
    }

    /**
     * @param array<string,mixed> $data
     * @param 'schema snapshot'|'migration plan'|'JSON artifact' $kind
     */
    public static function writeJson(string $path, array $data, bool $pretty, string $kind): void
    {
        $code = $kind === 'JSON artifact' ? ToolException::EXIT_IO : ToolException::EXIT_GENERIC;
        $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($pretty ? JSON_PRETTY_PRINT : 0));
        if ($json === false) {
            $label = $kind === 'JSON artifact' ? "{$kind}: {$path}" : $kind;
            throw new ToolException("Failed to encode {$label}", $code);
        }
        self::write($path, $json, $kind, $code);
    }

    /** @param array<string|MappingInput|null> $inputs Snapshot and approval files, mapping inputs or resolved hooks. */
    public static function checkOutput(string $path, array $inputs = []): void
    {
        $target = self::existingOutput($path);
        if ($target === null) {
            return;
        }
        foreach ($inputs as $input) {
            $overlap = $input instanceof MappingInput
                ? $input->containsXmlFile($target)
                : $input !== null && LocalPath::resolve($input) === $target;
            if ($overlap) {
                throw new ToolException("Schema output would overwrite an input: {$path}", ToolException::EXIT_INVALID_INPUT);
            }
        }
    }

    private static function existingOutput(string $path): ?string
    {
        if (!LocalPath::isLocal($path)) {
            throw new ToolException('Expected a local schema output file', ToolException::EXIT_INVALID_INPUT);
        }
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new ToolException('Expected a local, unlinked schema output file', ToolException::EXIT_INVALID_INPUT);
        }
        if (!is_dir(dirname($path))) {
            throw new ToolException("Schema output directory not found: {$path}", ToolException::EXIT_IO);
        }
        if (!file_exists($path)) {
            return null;
        }
        $target = LocalPath::resolve($path);
        $stat = @lstat($path);
        if ($target === false || $stat === false || !is_file($target) || $stat['nlink'] !== 1) {
            throw new ToolException('Expected a local, unlinked schema output file', ToolException::EXIT_INVALID_INPUT);
        }
        return $target;
    }

    public static function write(string $path, string $json, string $kind, int $code = ToolException::EXIT_GENERIC): void
    {
        self::checkOutput($path);
        $bytes = $json . PHP_EOL;
        if (@file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new ToolException("Failed to write {$kind}: {$path}", $code);
        }
    }

    /** @return list<string> */
    public static function plans(string $source): array
    {
        $source = trim($source);
        if ($source === '') {
            throw new ToolException('Missing value for --verify-chain');
        }
        if (!LocalPath::isLocal($source)) {
            throw new ToolException('Expected a local plan chain source', ToolException::EXIT_INVALID_INPUT);
        }
        if (is_file($source)) {
            return [$source];
        }
        [$root, $matches] = self::planMatches($source);
        $files = [];
        foreach ($matches as $path) {
            $file = LocalPath::resolve($path);
            if ($file === false || !is_file($file)) {
                continue;
            }
            if ($root === false || !LocalPath::contains($root, $file)) {
                throw new ToolException("Plan file escapes input root: {$path}", ToolException::EXIT_INVALID_INPUT);
            }
            $files[$file] = true;
        }
        if ($files === []) {
            throw new ToolException('No plan files found for --verify-chain: ' . $source);
        }
        ksort($files, SORT_STRING);
        return array_keys($files);
    }

    /** @return array{string|false, list<string>} Canonical root and candidate filenames. */
    private static function planMatches(string $source): array
    {
        if (is_dir($source)) {
            // A literal directory name can itself contain glob metacharacters.
            $names = @scandir($source, SCANDIR_SORT_NONE);
            if ($names === false) {
                throw new ToolException("Cannot list plan directory: {$source}", ToolException::EXIT_IO);
            }
            $matches = [];
            foreach ($names as $name) {
                if (!str_starts_with($name, '.') && str_ends_with($name, '.json')) {
                    $matches[] = rtrim($source, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
                }
            }
            return [LocalPath::resolve($source), $matches];
        }

        $first = strcspn($source, '*?[');
        if ($first === strlen($source)) {
            throw new ToolException('Plan chain source not found: ' . $source);
        }
        // The directory preceding the first wildcard bounds all matched files.
        $root = LocalPath::resolve(dirname(substr($source, 0, $first) . '*'));
        $matches = glob($source);
        if ($matches === false) {
            throw new ToolException("Cannot expand plan pattern: {$source}", ToolException::EXIT_IO);
        }
        return [$root, $matches];
    }
}
