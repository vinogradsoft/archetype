<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\MapColumns;
use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;

/** @internal One property per policy column and role across all calls on the same map. */
final class GraphPolicyValidator
{
    /** @var array<string, array<string, array{string, string}>> Property and declaration by map and column. */
    private array $sources = [];
    /** @var array<string, array<string, string>> Role by map and property. */
    private array $roles = [];

    public function __construct(private readonly LinkedMapping $linked) {}

    /** @param MapColumns<ResultMapIr>|MapColumns<WriteMapIr> $columns */
    public static function validateLocal(MapColumns $columns, string $context = ''): void
    {
        foreach ($columns->policyPaths as $name => $paths) {
            if (isset($paths[1])) {
                $id = $columns->map->getId();
                $kind = $columns->map instanceof WriteMapIr ? 'writeMap' : 'resultMap';
                throw (new MappingException(
                    "Duplicate policy column '{$name}' in {$kind} '{$id}' for '{$paths[0]}' and '{$paths[1]}'{$context}"
                ))->inDefinition($kind, $id, property: $columns->root($paths[1]));
            }
        }
    }

    public function validate(): void
    {
        $mapper = $this->linked->mapper;
        if ($mapper->getTenantColumn() === null && $mapper->getAuditActorParam() === null) {
            return;
        }
        $scoped = $missing = [];
        foreach ($mapper->getResultMaps() as $map) {
            foreach ([...$map->getInsertIds(), ...$map->getUpdateIds(), ...$map->getDeleteIds()] as $id) {
                $statement = $this->linked->statements[$id]->statement ?? null;
                if ($statement === null) {
                    continue; // The CRUD reference check reports an unknown statement.
                }
                $this->check($map, $statement);
                if ($statement->tenantColumn !== null) {
                    $scoped[$map->getId()] = true;
                }
            }
        }
        foreach ($mapper->getResultMaps() as $owner) {
            foreach (WriteGraph::relationStatements($owner) as [$id, $relation]) {
                $statement = $this->linked->statements[$id]->statement ?? null;
                if ($statement?->tenantColumn === null) {
                    continue;
                }
                if ($relation === null || $statement->signature === null) {
                    $this->check($owner, $statement, relation: true);
                    continue;
                }
                $inputs = $this->linked->relationArguments($owner, $statement, $relation);
                $this->check($owner, $statement, relation: true, useWriteMap: $inputs->writeOwner);
                $name = RelationQuery::key($owner, $relation);
                $types = [];
                foreach ($inputs->children as $target) {
                    $mapId = $target->getId();
                    $type = $this->linked->resultColumns[$mapId]->type;
                    $key = strtolower($type);
                    if (isset($types[$key])) {
                        throw (new MappingException(
                            "Ambiguous type '{$type}' on relation '{$name}' in statement '{$id}': "
                            . "resultMaps '{$types[$key]}' and '{$mapId}'"
                        ))->inDefinition('resultMap', $owner->getId(), property: $relation->getProperty());
                    }
                    $types[$key] = $mapId;
                    if ($this->check($target, $statement, relation: true, useWriteMap: $inputs->writeChild, child: $name)) {
                        $scoped[$mapId] = true;
                    } else {
                        $missing[] = [$owner, $relation, $statement, $inputs->children[0]->getId(), $mapId];
                    }
                }
            }
        }

        // A shared base may have a scoped case. A scoped base or child must have a path
        // on every child-taking call, even if only a later writeMap revealed the scope.
        foreach ($missing as [$owner, $relation, $statement, $base, $mapId]) {
            if (isset($scoped[$base]) || isset($scoped[$mapId])) {
                $name = RelationQuery::key($owner, $relation);
                throw (new MappingException(
                    "Missing tenant path for resultMap '{$mapId}' on relation '{$name}' "
                    . "in statement '{$statement->id}'. Map '{$statement->tenantColumn}' on the child."
                ))->inDefinition('resultMap', $owner->getId(), property: $relation->getProperty());
            }
        }
    }

    /** Return whether this call resolves a tenant on this side of the relation. */
    private function check(
        ResultMapIr $map,
        StatementIr $statement,
        bool $relation = false,
        bool $useWriteMap = true,
        ?string $child = null,
    ): bool {
        $id = $statement->id;
        $mapId = $map->getId();
        $context = $child === null ? '' : " on relation '{$child}'";
        $tenant = false;
        $bindings = $this->linked->policyBindings($map, $statement, $relation, $useWriteMap);
        foreach ($bindings as $role => [$column, $property, $source]) {
            // Keep the second declaration as the error location even if the first conflicts with another map.
            if (isset($source->policyPaths[$column][1])) {
                self::validateLocal($source, "{$context} in statement '{$id}'");
            }
            $tenant = $tenant || $role === 'tenant';
            [$other, $origin] = $this->sources[$mapId][$column] ?? [null, null];
            $prior = $this->roles[$mapId][$property] ?? null;
            $kind = $source->map instanceof ResultMapIr ? 'resultMap' : 'writeMap';
            $name = $source->map->getId();
            if ($other !== null && $other !== $property) {
                throw (new MappingException(
                    "Duplicate policy column '{$column}' for '{$id}'{$context}: {$origin} maps '{$other}', "
                    . "{$kind} '{$name}' maps '{$property}'"
                ))->inDefinition($kind, $name, property: $source->root($property));
            }
            if ($prior !== null && $prior !== $role) {
                $conflict = $role === 'tenant' || $prior === 'tenant' ? 'tenant and audit' : 'creator and editor';
                throw (new MappingException(
                    "Cannot use '{$property}' as both {$conflict} field in resultMap '{$mapId}' for '{$id}'{$context}"
                ))->inDefinition($kind, $name, property: $source->root($property));
            }
            $this->sources[$mapId][$column] ??= [$property, "{$kind} '{$name}'"];
            $this->roles[$mapId][$property] = $role;
        }
        return $tenant;
    }
}
