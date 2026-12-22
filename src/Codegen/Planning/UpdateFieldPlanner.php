<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Linking\LinkedMapping;

/** @internal Compiles one update chain for snapshotting, change detection and writes. */
final class UpdateFieldPlanner
{
    /** @param list<StatementIr> $statements */
    public static function plan(
        LinkedMapping $linked,
        ResultMapIr $map,
        array $statements
    ): UpdateFieldPlan {
        $properties = $masks = $allowlist = [];
        $optimistic = $fullOnlyStatement = null;
        foreach ($statements as $statement) {
            if ($statement->update?->optimisticLock) {
                if ($optimistic !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimistic = $statement;
            }
            $fields = self::properties($linked, $map, $statement);
            $properties += $fields;
            $keys = array_fill_keys(array_keys($fields), true);
            if (in_array('fields', $statement->getParamOrder(), true)) {
                $keys = self::mask($map, $statement, $keys);
                $masks[$statement->id] = $keys;
            } else {
                $fullOnlyStatement ??= $statement->id;
            }
            $allowlist += $keys;
        }
        if ($statements === []) {
            foreach ($map->getFields() as $field) {
                $properties[$field->getProperty()] = $field->getProperty();
            }
        }
        $required = [];
        $columns = $linked->resultColumns[$map->getId()];
        foreach ($properties as $path) {
            $required[$columns->root($path)] = true;
        }
        return new UpdateFieldPlan(
            $properties, $masks, $allowlist, $required, $optimistic?->update?->versionProperty, $fullOnlyStatement,
        );
    }

    /** @return array<string, string> */
    private static function properties(LinkedMapping $linked, ResultMapIr $map, StatementIr $statement): array
    {
        $properties = [];
        $write = $linked->writeFor($statement->id, $map);
        if ($write === null) {
            foreach ($map->getFields() as $field) {
                if ($field->getKind() !== FieldMapIr::KIND_ID) {
                    $properties[$field->getProperty()] = $field->getProperty();
                }
            }
        } else {
            $result = $linked->resultColumns[$map->getId()];
            foreach ($write->writeDeclarations as $path => $declaration) {
                $mode = $declaration->getWrite();
                if ($mode !== WriteFieldIr::WRITE_UPDATE && $mode !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                if (!$result->canReadPath($path)) {
                    throw new PropertyPlanException(
                        $write->map, $declaration->getProperty(),
                        "Cannot read '{$path}' from resultMap '{$map->getId()}' for update '{$statement->id}'",
                    );
                }
                $properties[isset($write->nested[$path]) ? $write->byPath[$path] : $path] = $path;
            }
        }
        $version = $statement->update?->versionProperty;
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
                "Cannot determine written fields for update '{$statement->id}' in resultMap '{$map->getId()}'. "
                . 'Use a single <set> with direct fields.* tests for partial graph updates.'
            );
        }
        $unmapped = array_key_first(array_diff_key($assignments, $keys));
        if ($unmapped !== null) {
            throw new \RuntimeException(
                "Unknown SET key 'fields.{$unmapped}' for update '{$statement->id}' in resultMap '{$map->getId()}'"
            );
        }
        $version = $statement->update?->versionProperty;
        if ($version !== null && !isset($assignments[$version])) {
            throw new \RuntimeException(
                "Missing SET key 'fields.{$version}' for optimistic update '{$statement->id}'"
            );
        }
        return array_intersect_key($keys, $assignments);
    }
}
