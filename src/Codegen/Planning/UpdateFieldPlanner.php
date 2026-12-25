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
    /**
     * @param list<StatementIr> $statements
     * @param array<string, GraphPolicyPlan> $policies
     */
    public static function plan(
        LinkedMapping $linked,
        ResultMapIr $map,
        array $statements,
        array $policies,
    ): UpdateFieldPlan {
        // Every step shares the allowlist. A creator stays protected even on updates without an actor.
        $protected = [];
        if ($linked->mapper->getTenantColumn() !== null || $linked->mapper->getAuditActorParam() !== null) {
            foreach ($statements as $statement) {
                foreach ($linked->policyFields($map, $statement) as $path) {
                    $protected[$path] = true;
                }
            }
        }

        $properties = $masks = $allowlist = [];
        $supplied = null;
        $optimistic = $fullOnlyStatement = null;
        foreach ($statements as $statement) {
            if ($statement->update?->optimisticLock) {
                if ($optimistic !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimistic = $statement;
            }
            $fields = self::properties($linked, $map, $statement);
            $outputs = $policies[$statement->id]->assignments ?? [];
            foreach ($outputs as $property => $_) {
                $fields[$property] = $property;
            }
            // Keep any input the application SQL explicitly reads, even on a scoped write.
            if ($outputs !== []) {
                foreach ($linked->statements[$statement->id]->paths as [$root, $property]) {
                    if ($property !== null && $root !== 'fields') {
                        unset($outputs[$property]);
                    }
                }
            }
            $supplied = $supplied === null ? $outputs : array_intersect_key($supplied, $outputs);
            $properties += $fields;
            $version = $statement->update?->versionProperty;
            if ($version !== null && isset($protected[$version])) {
                throw new StatementPlanException($statement, "Policy field '{$version}' cannot also be the optimistic version");
            }
            $keys = [];
            foreach ($fields as $key => $path) {
                if (!isset($protected[$key]) && !isset($protected[$path])) {
                    $keys[$key] = true;
                }
            }
            if ($statement->hasFieldMask()) {
                $keys = self::mask($map, $statement, $keys);
                $masks[$statement->id] = $keys;
            } else {
                $fullOnlyStatement ??= $statement->id;
            }
            GraphPolicyPlan::checkUpdate($linked, $statement);
            $allowlist += $keys;
        }
        if ($statements === []) {
            foreach ($map->getFields() as $field) {
                $properties[$field->getProperty()] = $field->getProperty();
            }
        }
        $required = [];
        $columns = $linked->resultColumns[$map->getId()];
        foreach (array_diff_key($properties, $supplied ?? []) as $path) {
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
            throw new StatementPlanException(
                $statement, "Unknown SET key 'fields.{$unmapped}' for update '{$statement->id}' in resultMap '{$map->getId()}'"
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
