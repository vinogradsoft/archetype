<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;

/** @internal Collect every emitter's output before a PHP array key can overwrite another class. */
final class GeneratedFiles
{
    /** @var array<string, string> */
    private array $files = [];

    /** @var array<string, string> */
    private array $owners = [];

    /** @param array<string, string> $files */
    public function add(string $source, array $files): void
    {
        foreach ($files as $relative => $contents) {
            $path = $this->normalizeRelativePath($relative);
            // PHP class names are case-insensitive even on a case-sensitive filesystem.
            $key = strtolower($path);
            if (isset($this->owners[$key])) {
                throw new \RuntimeException(
                    "Generation collision: {$relative} from {$source} conflicts with {$this->owners[$key]}"
                );
            }
            $this->owners[$key] = "{$relative} from {$source}";
            $this->files[$path] = $contents;
        }
    }

    /** @param array<string, MapperIr> $mappers keyed by input source */
    public function checkMappedTypes(GeneratorContext $context, array $mappers): void
    {
        foreach ($mappers as $source => $mapper) {
            $types = [];
            if ($mapper->getInterface() !== null) {
                $types[$mapper->getInterface()->name] = true;
            }
            foreach ([
                $mapper->getResultMaps(),
                $mapper->getEmbeddableMaps(),
                $mapper->getWriteMaps(),
                $mapper->getPropertyMaps(),
            ] as $maps) {
                foreach ($maps as $map) {
                    $types[$map->getType()] = true;
                }
            }
            foreach (array_keys($types) as $type) {
                // A global _Type starts with a PSR-0 separator. It is never a file to write.
                $path = $this->normalizeRelativePath(ltrim($context->psr0Path($type), '/'));
                $owner = $this->owners[strtolower($path)] ?? null;
                if ($owner !== null) {
                    throw new \RuntimeException(
                        "Generation collision: {$owner} conflicts with mapped type {$type} from {$source}"
                    );
                }
            }
        }
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->files;
    }

    private function normalizeRelativePath(string $relativePath): string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }
        if (
            $relativePath[0] === '/'
            || $relativePath[0] === '\\'
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $relativePath) === 1
        ) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }

        $segments = preg_split('/[\\\\\\/]+/', $relativePath);
        if (!is_array($segments)) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }

        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new \RuntimeException("Unsafe output path: {$relativePath}");
            }
            $normalized[] = $segment;
        }

        if ($normalized === []) {
            throw new \RuntimeException("Unsafe output path: {$relativePath}");
        }

        return implode('/', $normalized);
    }
}
