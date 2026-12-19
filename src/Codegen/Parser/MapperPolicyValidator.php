<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Policy configuration, reserved bindings and query cache regions. */
final class MapperPolicyValidator
{
    public function validateConfiguration(MapperIr $mapper): void
    {
        $tenantColumn = $mapper->getTenantColumn();
        $tenantParam = $mapper->getTenantParam();
        if (($tenantColumn !== null) !== ($tenantParam !== null)) {
            throw new MapperParseException(
                'tenantColumn and tenantParam must be configured together'
            );
        }

        $auditCreatedBy = $mapper->getAuditCreatedByColumn();
        $auditUpdatedBy = $mapper->getAuditUpdatedByColumn();
        $auditActorParam = $mapper->getAuditActorParam();
        if (($auditCreatedBy !== null || $auditUpdatedBy !== null) && $auditActorParam === null) {
            throw new MapperParseException(
                'auditActorParam is required when auditCreatedByColumn/auditUpdatedByColumn is configured'
            );
        }
        if ($auditActorParam !== null && $auditCreatedBy === null && $auditUpdatedBy === null) {
            throw new MapperParseException(
                'auditActorParam requires auditCreatedByColumn or auditUpdatedByColumn'
            );
        }
    }

    public function validateBindings(StatementIr $statement): void
    {
        $names = $statement->getBindNames();
        if ($names === []) {
            return;
        }
        $policyParams = [
            $statement->getTenantParam(), $statement->getWithDeletedParam(), $statement->getPolicyScopeParam(),
            ...$statement->getAuditBindParams(), ...$statement->getGlobalFilterParams(),
        ];
        foreach ($policyParams as $param) {
            if ($param !== null && in_array(explode('.', $param, 2)[0], $names, true)) {
                throw new MapperParseException("Bind name collides with policy parameter '{$param}' in {$statement->getId()}");
            }
        }
    }

    public function validateResultCacheEvictRegions(MapperIr $mapper): void
    {
        $knownRegions = array_fill_keys($mapper->queryCacheRegions(), true);

        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT) {
                continue;
            }
            foreach ($statement->getResultCacheEvictRegions() as $region) {
                if (isset($knownRegions[$region])) {
                    continue;
                }
                $kind = $statement->getKind();
                $id = $statement->getId();
                throw new MapperParseException(
                    "Unknown cacheEvictRegions region '{$region}' in <{$kind} id=\"{$id}\">"
                );
            }
        }
    }
}
