<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\LinkedMapping;

/** @internal Read aliases and physical write columns serve different purposes in key recovery. */
final class CollectionKeyColumnCandidates
{
    /**
     * @param string[] $ids
     * @return array<string, string>
     */
    public static function forWrites(LinkedMapping $linked, ResultMapIr $map, array $ids): array
    {
        $sets = [];
        foreach ($ids as $id) {
            $write = $linked->writeFor($id, $map);
            if ($write !== null) {
                $sets[] = $write->properties;
            }
        }
        return self::combine(...$sets);
    }

    /**
     * Keep an ambiguous column excluded for the entire group, even if its first path recurs.
     * @param array<string, string> ...$sets
     * @return array<string, string>
     */
    public static function combine(array ...$sets): array
    {
        $paths = [];
        foreach ($sets as $set) {
            foreach ($set as $column => $path) {
                $paths[$column] = !array_key_exists($column, $paths) || $paths[$column] === $path ? $path : null;
            }
        }
        return array_filter($paths, static fn(?string $path): bool => $path !== null);
    }

    /**
     * @param MapColumns<ResultMapIr> $read
     * @param string[] $order
     * @param array<string, string> $columns
     * @param array<string, string> $properties
     * @return array<string, list<string>>|null Snapshot names per parameter, in lookup order.
     */
    public static function forSnapshot(MapColumns $read, array $order, array $columns, array $properties): ?array
    {
        $fields = [];
        foreach ($order as $name) {
            $property = $properties[$name] ?? '';
            $column = $columns[$name] ?? '';
            // A write-only property can still hold its PHP default after hydration.
            if ($column === '' || !isset($read->byPath[$property])) {
                return null;
            }
            $fields[$name] = $property !== $column && !isset($read->nested[$property]) ? [$property, $column] : [$column];
        }
        return $fields;
    }
}
