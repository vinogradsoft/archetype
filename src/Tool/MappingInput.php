<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\XmlMerge\XmlMergeResult;
use Archetype\XmlMerge\XmlMergeService;

/** @internal Canonical input paths for the mapping commands. */
final class MappingInput
{
    /** @var array<string, true> */
    private array $xmlFiles = [];
    /** @var list<string> */
    public readonly array $phpFiles;
    private readonly string $root;

    public function __construct(
        private readonly string $path,
        private readonly int $errorCode = ToolException::EXIT_INVALID_INPUT,
        bool $includePhp = false,
    ) {
        $real = realpath($path);
        if ($real === false || (!is_dir($real) && !is_file($real))) {
            throw new ToolException("Input path not found: {$path}", $errorCode);
        }
        if (is_file($real)) {
            $this->root = dirname($real);
            $this->phpFiles = [];
            if (!$includePhp || strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'xml') {
                $this->xmlFiles[$real] = true;
            }
            return;
        }

        $this->root = $real;
        $phpFiles = [];
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($entries as $entry) {
            if (!$entry->isFile()) {
                continue;
            }
            $extension = strtolower($entry->getExtension());
            if ($extension === 'xml') {
                $this->addXml($entry->getPathname());
            } elseif ($includePhp && $extension === 'php') {
                $file = $entry->getRealPath();
                if ($file !== false && $this->contains($file)) {
                    $phpFiles[$file] = true;
                }
            }
        }
        ksort($phpFiles, SORT_STRING);
        $this->phpFiles = array_keys($phpFiles);
    }

    public function addHybridXml(string $relativePath, string $interface): string
    {
        return $this->addXml($this->root . DIRECTORY_SEPARATOR . $relativePath, $interface);
    }

    public function hasXml(): bool
    {
        return $this->xmlFiles !== [];
    }

    public function merge(bool $failOnConflict = true): XmlMergeResult
    {
        if (!$this->hasXml()) {
            throw new ToolException("No XML files found in mapping directory: {$this->path}", $this->errorCode);
        }
        $files = array_keys($this->xmlFiles);
        sort($files, SORT_STRING);
        try {
            return (new XmlMergeService())->mergeFiles($files, $failOnConflict);
        } catch (\RuntimeException $error) {
            throw new ToolException($error->getMessage(), $this->errorCode);
        }
    }

    /** A validation error may involve several files, even when the last one only adds a fragment. */
    public static function parseError(XmlMergeResult $merged, string|int $key, \Throwable $error): string
    {
        // PHP converts a numeric namespace to an integer array key before validation.
        $files = array_keys($merged->mapperKeyByFile, (string)$key, true);
        $source = count($files) === 1 ? $files[0] : $key . ' [' . implode(', ', $files) . ']';
        return $source . ': ' . $error->getMessage();
    }

    private function addXml(string $path, ?string $interface = null): string
    {
        $file = realpath($path);
        if ($file === false || !is_file($file)) {
            $message = $interface === null
                ? "Failed to resolve XML file: {$path}"
                : "Hybrid XML file not found: {$path} (referenced by {$interface})";
            throw new ToolException($message, $this->errorCode);
        }
        if (!$this->contains($file)) {
            throw new ToolException("XML file escapes input root via symlink: {$path}", $this->errorCode);
        }
        $this->xmlFiles[$file] = true;
        return $file;
    }

    private function contains(string $file): bool
    {
        return str_starts_with($file, rtrim($this->root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }
}
