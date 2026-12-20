<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteFieldIr;

/** @internal Compiles one update chain for snapshotting, change detection and writes. */
final class UpdateFieldPlanner
{
    /** @param list<StatementIr> $statements */
    public static function plan(
        MapperIr $mapper,
        ResultMapIr $map,
        array $statements
    ): UpdateFieldPlan {
        $properties = $masks = $allowlist = [];
        $optimistic = $fullOnlyStatement = null;
        foreach ($statements as $statement) {
            if ($statement->isOptimisticLock()) {
                if ($optimistic !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimistic = $statement;
            }
            $fields = self::properties($mapper, $map, $statement);
            $properties += $fields;
            $keys = array_fill_keys(array_keys($fields), true);
            if (in_array('fields', $statement->getParamOrder(), true)) {
                $keys = self::mask($map, $statement, $keys);
                $masks[$statement->getId()] = $keys;
            } else {
                $fullOnlyStatement ??= $statement->getId();
            }
            $allowlist += $keys;
        }
        if ($statements === []) {
            foreach ($map->getFields() as $field) {
                $properties[$field->getProperty()] = $field->getProperty();
            }
        }
        return new UpdateFieldPlan($properties, $masks, $allowlist, $optimistic?->getVersionProperty(), $fullOnlyStatement);
    }

    /** @return array<string, string> */
    private static function properties(MapperIr $mapper, ResultMapIr $map, StatementIr $statement): array
    {
        $properties = [];
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            foreach ($map->getFields() as $field) {
                if ($field->getKind() !== FieldMapIr::KIND_ID) {
                    $properties[$field->getProperty()] = $field->getProperty();
                }
            }
        } else {
            $writeMap = $mapper->getWriteMap($writeMapId)
                ?? throw new \LogicException("Unknown writeMap id: {$writeMapId}");
            foreach (WriteMapColumnPlanner::plan($mapper, $writeMap) as $column => $field) {
                if ($field['write'] === WriteFieldIr::WRITE_UPDATE || $field['write'] === WriteFieldIr::WRITE_BOTH) {
                    $key = isset($field['embeddable']) ? $column : $field['property'];
                    $properties[$key] = $field['property'];
                }
            }
        }
        $version = $statement->getVersionProperty();
        if ($version !== null) {
            $properties[$version] = $version;
        }
        return $properties;
    }

    /**
     * @param array<string, true> $keys
     * @return array<string, true>
     */
    private static function mask(ResultMapIr $map, StatementIr $statement, array $keys): array
    {
        $assignments = FieldSetPlanner::assignmentKeys($statement);
        if ($assignments === null) {
            throw new \RuntimeException(
                "Cannot determine written fields for update '{$statement->getId()}' in resultMap '{$map->getId()}'. "
                . 'Use a single <set> with direct fields.* tests for partial graph updates.'
            );
        }
        $unmapped = array_key_first(array_diff_key($assignments, $keys));
        if ($unmapped !== null) {
            throw new \RuntimeException(
                "Unknown SET key 'fields.{$unmapped}' for update '{$statement->getId()}' in resultMap '{$map->getId()}'"
            );
        }
        $version = $statement->getVersionProperty();
        if ($version !== null && !isset($assignments[$version])) {
            throw new \RuntimeException(
                "Missing SET key 'fields.{$version}' for optimistic update '{$statement->getId()}'"
            );
        }
        return array_intersect_key($keys, $assignments);
    }
}
