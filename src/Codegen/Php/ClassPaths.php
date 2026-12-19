<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\MappingException;

/** @internal PSR-0 destinations also identify classes on case-insensitive filesystems. */
final class ClassPaths
{
    /** @var array<string, string> */
    private array $owners = [];

    public function claim(string $relative, string $source): string
    {
        $path = $this->normalizeRelativePath($relative);
        $key = strtolower($path);
        if (isset($this->owners[$key])) {
            throw new MappingException(
                "Generation collision: {$relative} from {$source} conflicts with {$this->owners[$key]}"
            );
        }
        $this->owners[$key] = "{$relative} from {$source}";
        return $path;
    }

    /** @param array<string, MapperIr> $mappers keyed by input source */
    public function checkMappedTypes(array $mappers): void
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
                $path = $this->normalizeRelativePath(ltrim(GeneratedNames::psr0Path($type), '/'));
                $owner = $this->owners[strtolower($path)] ?? null;
                if ($owner !== null) {
                    throw new MappingException(
                        "Generation collision: {$owner} conflicts with mapped type {$type} from {$source}"
                    );
                }
            }
        }
    }

    private function normalizeRelativePath(string $relativePath): string
    {
        if ($relativePath === '' || str_contains($relativePath, "\0")) {
            throw new MappingException("Unsafe output path: {$relativePath}");
        }
        if (
            $relativePath[0] === '/'
            || $relativePath[0] === '\\'
            || preg_match('/^[A-Za-z]:[\\\\\\/]/', $relativePath) === 1
        ) {
            throw new MappingException("Unsafe output path: {$relativePath}");
        }

        $segments = preg_split('/[\\\\\\/]+/', $relativePath);
        if (!is_array($segments)) {
            throw new MappingException("Unsafe output path: {$relativePath}");
        }

        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new MappingException("Unsafe output path: {$relativePath}");
            }
            $normalized[] = $segment;
        }

        if ($normalized === []) {
            throw new MappingException("Unsafe output path: {$relativePath}");
        }

        return implode('/', $normalized);
    }
}
