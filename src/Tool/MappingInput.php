<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlDialect;
use Archetype\XmlMerge\XmlMergeResult;
use Archetype\XmlMerge\XmlMergeService;

/** @internal Canonical input paths for the mapping commands. */
final class MappingInput
{
    /** @var array<string, array<string, true>> XML paths grouped by input in argument order. */
    private array $xmlByInput = [];
    /** @var array<string, string> PHP file => root for its relative XML references. */
    public readonly array $phpFiles;

    /** @param array<mixed> $paths Unvalidated command or tool arguments. */
    public function __construct(
        array $paths,
        private readonly int $errorCode = ToolException::EXIT_INVALID_INPUT,
        bool $includePhp = false,
    ) {
        if ($paths === [] || !array_is_list($paths)) {
            throw new ToolException('Expected a non-empty list of mapping paths', $errorCode);
        }
        foreach ($paths as $index => $path) {
            if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
                throw new ToolException('Invalid mapping path at position ' . ($index + 1), $errorCode);
            }
            $real = realpath($path);
            if ($real === false || (!is_dir($real) && !is_file($real))) {
                throw new ToolException("Input path not found: {$path}", $errorCode);
            }
            unset($this->xmlByInput[$real]);
            $this->xmlByInput[$real] = [];
        }

        $phpFiles = [];
        foreach (array_keys($this->xmlByInput) as $root) {
            if (is_file($root)) {
                $this->xmlByInput[$root][$root] = true;
                continue;
            }
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($entries as $entry) {
                if (!$entry->isFile()) {
                    continue;
                }
                $extension = strtolower($entry->getExtension());
                if ($extension === 'xml') {
                    $this->addXml($root, $entry->getPathname());
                } elseif ($includePhp && $extension === 'php') {
                    $file = $entry->getRealPath();
                    if ($file !== false && self::contains($root, $file)) {
                        $phpFiles[$file] = $root;
                    }
                }
            }
        }
        ksort($phpFiles, SORT_STRING);
        $this->phpFiles = $phpFiles;
    }

    public static function dialect(?string $raw): ?SqlDialect
    {
        if ($raw === null || strtolower(trim($raw)) === 'auto') {
            return null;
        }
        return SqlDialect::fromName($raw) ?? throw new ToolException(
            "Invalid --dialect '{$raw}', expected auto|pg|mysql|mariadb|sqlite",
            ToolException::EXIT_INVALID_INPUT
        );
    }

    public function addHybridXml(string $root, string $relativePath, string $interface): string
    {
        return $this->addXml($root, $root . DIRECTORY_SEPARATOR . $relativePath, $interface);
    }

    public function hasXml(): bool
    {
        return array_any($this->xmlByInput, static fn(array $files): bool => $files !== []);
    }

    public function merge(bool $failOnConflict = true): XmlMergeResult
    {
        $ordered = [];
        foreach ($this->xmlByInput as $files) {
            ksort($files, SORT_STRING);
            foreach ($files as $file => $_) {
                $ordered[] = $file;
            }
        }
        if ($ordered === []) {
            throw new ToolException('No XML files found in mapping inputs: ' . implode(', ', array_keys($this->xmlByInput)), $this->errorCode);
        }
        try {
            return (new XmlMergeService())->mergeFiles($ordered, $failOnConflict);
        } catch (\RuntimeException $error) {
            throw new ToolException($error->getMessage(), $this->errorCode);
        }
    }

    /** A validation error may involve several files, even when the last one only adds a fragment. */
    public static function parseError(XmlMergeResult $merged, string|int $key, \Throwable $error): string
    {
        if ($error instanceof MappingException) {
            $source = match (true) {
                $error->fragmentId !== null => $merged->origin((string)$key, 'sql', $error->fragmentId),
                $error->definitionKind !== null => $merged->origin(
                    (string)$key, $error->definitionKind, $error->definitionId, occurrence: $error->definitionOccurrence,
                ),
                // A conflicting attribute also carries the method ID, but has no XML source line.
                $error->statementId !== null && $error->xmlLine !== null => $merged->origin(
                    (string)$key, 'statement', $error->statementId, $error->statementProfile,
                ),
                default => null,
            };
            if ($source !== null) {
                $line = $source->lineAt($error->lineOffset, $error->memberIndex);
                $where = $source->sourceFile . ($line > 0 ? ':' . $line : '');
                return $where . ': ' . $error->description;
            }
        }
        // PHP converts a numeric namespace to an integer array key before validation.
        $files = array_keys($merged->mapperKeyByFile, (string)$key, true);
        $source = count($files) === 1 ? $files[0] : $key . ' [' . implode(', ', $files) . ']';
        return $source . ': ' . $error->getMessage();
    }

    private function addXml(string $root, string $path, ?string $interface = null): string
    {
        $file = realpath($path);
        if ($file === false || !is_file($file)) {
            $message = $interface === null
                ? "Failed to resolve XML file: {$path}"
                : "Hybrid XML file not found: {$path} (referenced by {$interface})";
            throw new ToolException($message, $this->errorCode);
        }
        if (!self::contains($root, $file)) {
            throw new ToolException("XML file escapes input root via symlink: {$path}", $this->errorCode);
        }
        $this->xmlByInput[$root][$file] = true;
        return $file;
    }

    private static function contains(string $root, string $file): bool
    {
        return str_starts_with($file, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }
}
