<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

final class CollectionKeyColumnCandidates
{
    /**
     * @param array<string, mixed> $writeMapColumns
     * @return string[]
     */
    public static function forProperty(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $column,
        ?string $property = null,
        array $writeMapColumns = []
    ): array {
        $candidates = [];
        if ($column !== '') {
            $candidates[$column] = true;
        }

        if (is_string($property) && $property !== '') {
            foreach (self::resultMapColumnsForProperty($mapper, $resultMap, $property) as $candidate) {
                if ($candidate !== '') {
                    $candidates[$candidate] = true;
                }
            }

            foreach (WriteMapPropertyMatcher::columnsForProperty($writeMapColumns, $property) as $candidate) {
                if ($candidate !== '') {
                    $candidates[$candidate] = true;
                }
            }
        }

        return array_keys($candidates);
    }

    /**
     * @return string[]
     */
    private static function resultMapColumnsForProperty(MapperIr $mapper, ResultMapIr $resultMap, string $property): array
    {
        if (!str_contains($property, '.')) {
            $columns = [];
            foreach ($resultMap->getFields() as $field) {
                if ($field->getProperty() === $property && $field->getColumn() !== '') {
                    $columns[] = $field->getColumn();
                }
            }

            return $columns;
        }

        [$root, $tail] = explode('.', $property, 2);
        $embeddable = $resultMap->findEmbeddable($root);
        if ($embeddable === null || $tail === '') {
            return [];
        }

        $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
        if ($embeddableMap === null) {
            return [];
        }

        $prefix = $embeddable->getColumnPrefix() ?? '';
        $columns = [];
        foreach ($embeddableMap->getFields() as $field) {
            if ($field->getProperty() === $tail && $field->getColumn() !== '') {
                $columns[] = $prefix . $field->getColumn();
            }
        }

        return $columns;
    }
}
