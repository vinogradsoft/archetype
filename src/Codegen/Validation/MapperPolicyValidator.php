<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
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
        $key = $statement->insert?->selectKey;
        if ($key !== null) {
            // The key runs in a separate method. INSERT locals are not in scope there.
            foreach ([...$key->inputs->params, ...$key->inputs->textParams] as $path) {
                $root = explode('.', $path, 2)[0];
                if (in_array($root, $names, true)) {
                    throw new MappingException(
                        "Bind '{$root}' is unavailable to selectKey in insert '{$statement->id}'. Use a method parameter."
                    );
                }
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
