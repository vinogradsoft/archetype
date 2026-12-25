<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** @internal Select the same default map for a declared type or a runtime object. */
final class DefaultPropertyMap
{
    /**
     * @template T
     * @param array<string, T> $maps
     * @return T|null
     */
    public static function forType(string $type, array $maps): mixed
    {
        if ($maps === []) {
            return null;
        }
        $key = strtolower($type);
        if (isset($maps[$key])) {
            return $maps[$key];
        }
        $matches = [];
        foreach ($maps as $name => $map) {
            if (is_a($type, $name, true)) {
                $matches[$name] = $map;
            }
        }
        foreach ($matches as $name => $map) {
            if (count($matches) === 1
                || array_all($matches, static fn(mixed $_, string $parent): bool => is_a($name, $parent, true))) {
                return $map;
            }
        }
        if ($matches !== []) {
            throw new \RuntimeException("Ambiguous default propertyMap for {$type}: " . implode(', ', array_keys($matches)));
        }
        return null;
    }
}
