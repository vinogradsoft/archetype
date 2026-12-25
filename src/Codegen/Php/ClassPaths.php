<?php
declare(strict_types=1);

namespace Archetype\Codegen\Php;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\MappingException;
use Archetype\Util\LocalPath;

/** @internal PSR-0 destinations also identify classes on case-insensitive filesystems. */
final class ClassPaths
{
    // Win32 reserves device names even with extensions. The extra digits are ¹, ² and ³
    // in UTF-8 or the single-byte encoding accepted by custom generators.
    private const string WINDOWS_DEVICE = '(?:CON|PRN|AUX|NUL|CONIN\$|CONOUT\$|(?:COM|LPT)(?:[1-9]|\xC2?[\xB9\xB2\xB3]))';
    private const string INVALID_PATH = '~(?:^|/)' . self::WINDOWS_DEVICE . ' *(?:[./]|\z)'
        . '|[<>:"|?*\x00-\x1F]|[. ](?:/|\z)~i';

    /** @var array<string, string> */
    private array $owners = [];

    public function claim(string $relative, string $source): string
    {
        return $this->claimAll([$relative], $source)[$relative];
    }

    /**
     * @param list<string> $paths
     * @return array<string, string> Original paths to normalized paths.
     */
    public function claimAll(array $paths, string $source): array
    {
        $claims = $normalized = [];
        foreach ($paths as $relative) {
            $path = $this->normalizeRelativePath($relative);
            if (preg_match(self::INVALID_PATH, $path) === 1) {
                // Only split again for the diagnostic. The same rule matches a single component.
                $invalid = preg_grep(self::INVALID_PATH, explode('/', $path));
                $component = $invalid === false ? $path : reset($invalid);
                throw new MappingException(
                    "Invalid Windows path component '{$component}' in {$relative} from {$source}"
                );
            }
            $key = strtolower($path);
            $owner = $this->owners[$key] ?? $claims[$key] ?? null;
            if ($owner !== null) {
                throw new MappingException("Generation collision: {$relative} from {$source} conflicts with {$owner}");
            }
            $claims[$key] = "{$relative} from {$source}";
            $normalized[$relative] = $path;
        }
        $this->owners += $claims;
        return $normalized;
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
        if (!LocalPath::isRelative($relativePath)) {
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
