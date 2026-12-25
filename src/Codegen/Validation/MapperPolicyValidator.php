<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;

/** @internal Policy configuration, reserved bindings and query cache regions. */
final class MapperPolicyValidator
{
    public function validateConfiguration(MapperIr $mapper): void
    {
        $tenantColumn = $mapper->getTenantColumn();
        $tenantParam = $mapper->getTenantParam();
        if (($tenantColumn !== null) !== ($tenantParam !== null)) {
            throw new MappingException(
                'tenantColumn and tenantParam must be configured together'
            );
        }

        $auditCreatedBy = $mapper->getAuditCreatedByColumn();
        $auditUpdatedBy = $mapper->getAuditUpdatedByColumn();
        $auditActorParam = $mapper->getAuditActorParam();
        if (($auditCreatedBy !== null || $auditUpdatedBy !== null) && $auditActorParam === null) {
            throw new MappingException(
                'auditActorParam is required when auditCreatedByColumn/auditUpdatedByColumn is configured'
            );
        }
        if ($auditActorParam !== null && $auditCreatedBy === null && $auditUpdatedBy === null) {
            throw new MappingException(
                'auditActorParam requires auditCreatedByColumn or auditUpdatedByColumn'
            );
        }
    }

    /** A read alias may differ from the physical name, but a policy cannot identify two properties. */
    public function validateGraphColumns(LinkedMapping $linked): void
    {
        $mapper = $linked->mapper;
        if ($mapper->getTenantColumn() === null && $mapper->getAuditActorParam() === null) {
            return;
        }
        $sources = $roles = [];
        foreach ($this->policyCalls($linked) as [$map, $id, $relation]) {
            $statement = $linked->statements[$id]->statement;
            $mapId = $map->getId();
            foreach ($linked->policyBindings($map, $statement, $relation) as $role => [$column, $property, $source]) {
                [$other, $origin] = $sources[$mapId][$column] ?? [null, null];
                $prior = $roles[$mapId][$property] ?? null;
                $kind = $source->map instanceof ResultMapIr ? 'resultMap' : 'writeMap';
                $name = $source->map->getId();
                if ($other !== null && $other !== $property) {
                    throw (new MappingException(
                        "Duplicate policy column '{$column}' for '{$id}': {$origin} maps '{$other}', "
                        . "{$kind} '{$name}' maps '{$property}'"
                    ))->inDefinition($kind, $name, property: $source->root($property));
                }
                if ($prior !== null && $prior !== $role) {
                    $conflict = $role === 'tenant' || $prior === 'tenant' ? 'tenant and audit' : 'creator and editor';
                    throw (new MappingException(
                        "Cannot use '{$property}' as both {$conflict} field in resultMap '{$mapId}' for '{$id}'"
                    ))->inDefinition($kind, $name, property: $source->root($property));
                }
                $sources[$mapId][$column] ??= [$property, "{$kind} '{$name}'"];
                $roles[$mapId][$property] = $role;
            }
        }
    }

    /** @return \Generator<int, array{ResultMapIr, string, bool}> */
    private function policyCalls(LinkedMapping $linked): \Generator
    {
        foreach ($linked->mapper->getResultMaps() as $map) {
            foreach ([...$map->getInsertIds(), ...$map->getUpdateIds(), ...$map->getDeleteIds()] as $id) {
                yield [$map, $id, false];
            }
            foreach (WriteGraph::relationStatements($map) as [$id, $child]) {
                if (!isset($linked->statements[$id]->statement->tenantColumn)) {
                    continue;
                }
                yield [$map, $id, true];
                $target = $child === null ? null : ($linked->graph->targets($map, $child)[0] ?? null);
                if ($target !== null) {
                    yield [$target, $id, true];
                }
            }
        }
    }

    public function validateBindings(StatementIr $statement): void
    {
        $names = $statement->inputs->bindNames;
        if ($names === []) {
            return;
        }
        $policyParams = [
            $statement->tenantParam, $statement->select?->withDeletedParam, $statement->select?->policyScopeParam,
            $statement->write?->auditActorParam, ...($statement->select->globalFilterParams ?? []),
        ];
        foreach ($policyParams as $param) {
            if ($param !== null && in_array(explode('.', $param, 2)[0], $names, true)) {
                throw new MappingException("Bind name collides with policy parameter '{$param}' in {$statement->id}");
            }
        }
    }

    /** @param list<string> $regions */
    public function validateResultCacheEvictRegions(MapperIr $mapper, array $regions): void
    {
        $knownRegions = array_fill_keys($regions, true);

        foreach ($mapper->getStatements() as $statement) {
            if ($statement->write === null) {
                continue;
            }
            foreach ($statement->write->cacheEvictRegions as $region) {
                if (isset($knownRegions[$region])) {
                    continue;
                }
                $kind = $statement->kind;
                $id = $statement->id;
                throw (new MappingException(
                    "Unknown cacheEvictRegions region '{$region}' in <{$kind} id=\"{$id}\">"
                ))->inStatement($statement);
            }
        }
    }
}
