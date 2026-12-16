<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class WriteMapColumnPlanner
{
    /**
     * @return array<string, array{property:string, write:string, embeddable?:EmbeddableMapIr}>
     */
    public static function plan(MapperIr $mapper, ?WriteMapIr $writeMap): array
    {
        if ($writeMap === null) {
            return [];
        }

        $columns = [];
        foreach ($writeMap->getFields() as $field) {
            $columns[$field->getColumn()] = [
                'property' => $field->getProperty(),
                'write' => $field->getWrite(),
            ];
        }
        foreach ($writeMap->getEmbeddables() as $ref) {
            $map = $mapper->getEmbeddableMap($ref->getMapId())
                ?? throw new \LogicException("Unknown embeddableMap id: {$ref->getMapId()}");
            $prefix = $ref->getColumnPrefix() ?? '';
            foreach ($map->getFields() as $field) {
                $columns[$prefix . $field->getColumn()] = [
                    'property' => $ref->getProperty() . '.' . $field->getProperty(),
                    'write' => $ref->getWrite(),
                    'embeddable' => $map,
                ];
            }
        }

        return $columns;
    }

    /** @return array<string, string> */
    public static function properties(MapperIr $mapper, ?WriteMapIr $writeMap): array
    {
        return array_map(static fn(array $column): string => $column['property'], self::plan($mapper, $writeMap));
    }
}
