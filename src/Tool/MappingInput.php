<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlDialect;
use Archetype\Util\LocalPath;
use Archetype\XmlMerge\XmlInputException;
use Archetype\XmlMerge\XmlMergeResult;
use Archetype\XmlMerge\XmlMergeService;

/** @internal Canonical input paths for the mapping commands. */
final class MappingInput
{
    /** @var array<string, array<string, true>> XML paths grouped by input in argument order. */
    private array $xmlByInput = [];
    /** @var array<string, string> PHP file => root for its relative XML references. */
    public readonly array $phpFiles;

    /**
     * @param array<mixed> $paths
     * @phpstan-assert non-empty-list<string> $paths
     */
    public static function assertPathList(array $paths, int $errorCode = ToolException::EXIT_INVALID_INPUT): void
    {
        if ($paths === [] || !array_is_list($paths)) {
            throw new ToolException('Expected a non-empty list of mapping paths', $errorCode);
        }
        foreach ($paths as $index => $path) {
            if (!is_string($path) || !LocalPath::isLocal($path)) {
                throw new ToolException('Invalid mapping path at position ' . ($index + 1), $errorCode);
            }
        }
    }

    /** @param array<mixed> $paths Unvalidated command or tool arguments. */
    public function __construct(
        public readonly array $paths,
        private readonly int $errorCode = ToolException::EXIT_INVALID_INPUT,
        private readonly bool $includePhp = false,
    ) {
        self::assertPathList($paths, $errorCode);
        foreach ($paths as $path) {
            $real = LocalPath::resolve($path);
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
                    if ($file !== false && LocalPath::contains($root, $file)) {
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
        if (!isset($this->xmlByInput[$root]) || !LocalPath::isRelative($relativePath)) {
            throw new ToolException("Expected a relative XML path for {$interface}", $this->errorCode);
        }
        return $this->addXml($root, $root . DIRECTORY_SEPARATOR . $relativePath, $interface);
    }

    public function hasXml(): bool
    {
        return array_any($this->xmlByInput, static fn(array $files): bool => $files !== []);
    }

    /** A discovered .xml link can point to a file with a different extension. */
    public function containsXmlFile(string $canonicalPath): bool
    {
        return array_any($this->xmlByInput, static fn(array $files): bool => isset($files[$canonicalPath]));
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
            $message = $error->getMessage();
            if ($error instanceof XmlInputException && $error->looksLikePhp && isset($this->xmlByInput[$error->path])) {
                $hint = $this->includePhp
                    ? 'For PHP attributes, make the interface in the .php file autoloadable and pass its directory to --in.'
                    : 'This input accepts XML mappings only.';
                $message = "{$error->path}: Expected XML. This file looks like PHP. {$hint}";
            }
            throw new ToolException($message, $this->errorCode, $error);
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
        $file = LocalPath::resolve($path);
        if ($file === false || !is_file($file)) {
            $message = $interface === null
                ? "Failed to resolve XML file: {$path}"
                : "Hybrid XML file not found: {$path} (referenced by {$interface})";
            throw new ToolException($message, $this->errorCode);
        }
        if (!LocalPath::contains($root, $file)) {
            throw new ToolException("XML file escapes input root via symlink: {$path}", $this->errorCode);
        }
        $this->xmlByInput[$root][$file] = true;
        return $file;
    }
}
