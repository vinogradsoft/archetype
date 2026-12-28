<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedStatement;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlDialect;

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

    public function validateSql(StatementIr $statement, ?SqlDialect $target): void
    {
        if (($target !== null && $target->lexerMode() !== 'mysql') || $statement->insert?->upsert?->dialect === 'pg') {
            return;
        }
        try {
            if ($statement->hasSqlPolicy()) {
                SqlBoundaries::assertMySqlPolicyQuotes($statement->sql, $statement->id, template: true);
                foreach ($statement->select->globalFilters ?? [] as $filter) {
                    SqlBoundaries::assertMySqlPolicyQuotes($filter, $statement->id, template: true);
                }
            }
            $key = $statement->insert?->selectKey;
            if ($key?->scope !== null) {
                SqlBoundaries::assertMySqlPolicyQuotes($key->sql, $statement->id, template: true);
                foreach ($key->scope->globalFilters as $filter) {
                    SqlBoundaries::assertMySqlPolicyQuotes($filter, $statement->id, template: true);
                }
            }
        } catch (\RuntimeException $error) {
            throw new MappingException($error->getMessage(), previous: $error);
        }
    }

    public function validateBindings(LinkedStatement $method): void
    {
        $statement = $method->statement;
        $policyParams = [
            'tenantParam' => $statement->tenantParam,
            'withDeletedParam' => $statement->select?->withDeletedParam,
            'policyScopeParam' => $statement->select?->policyScopeParam,
            'auditActorParam' => $statement->write?->auditActorParam,
        ];
        $this->validateRoles($method, $policyParams);

        $names = $statement->inputs->bindNames;
        if ($names === []) {
            return;
        }
        foreach ([...$policyParams, ...($statement->select->globalFilterParams ?? [])] as $param) {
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

    /** @param array<string, ?string> $policyParams Role to declared argument name. */
    private function validateRoles(LinkedStatement $method, array $policyParams): void
    {
        $statement = $method->statement;
        $roles = [];
        foreach ($policyParams as $role => $name) {
            if ($name !== null) {
                $roles[$name][$role] = true;
            }
        }
        // A table lookup shares the INSERT's arguments. Even a bare filter path can resolve to an object member.
        $read = $statement->select ?? $statement->insert?->selectKey?->scope;
        foreach ($read->globalFilterParams ?? [] as $path) {
            [$name] = $method->paths[$path];
            $roles[$name]['globalFilter'] = true;
        }
        foreach ($roles as $name => $assigned) {
            if (count($assigned) > 1) {
                throw new MappingException(
                    "Statement '{$statement->id}' uses parameter '{$name}' for multiple policy roles ("
                    . implode(', ', array_keys($assigned)) . '). Use a separate argument for each role.'
                );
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
