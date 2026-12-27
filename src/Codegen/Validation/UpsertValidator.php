<?php
declare(strict_types=1);

namespace Archetype\Codegen\Validation;

use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Dialect\UpsertDialectResolver;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\UpsertIr;
use Archetype\Codegen\MappingException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Sql\SqlLexicalRules;

/** @internal Check the selected declaration on partial and complete mappings without rewriting its template. */
final class UpsertValidator
{
    public static function validate(MapperIr $mapper, StatementIr $statement, ?SqlDialect $target): void
    {
        $insert = $statement->insert;
        if ($insert?->upsert === null) {
            return;
        }
        $name = $insert->upsert->dialect;
        $upsert = UpsertDialectResolver::resolve($name);
        if ($upsert === null || $upsert->name !== $name) {
            throw new MappingException("Unsupported upsert dialect '{$name}'");
        }
        if ($insert->returning !== null && !$upsert->supportsReturning) {
            throw new MappingException('returning with upsert is supported only for upsert="pg"');
        }
        try {
            if ($target !== null) {
                SqlGrammar::forDialect($target)->assertUpsert($name);
            }
            self::validateTenant($statement, $insert->upsert);
            self::validateCreationColumns($mapper, $insert->upsert);
            $modes = UpsertDialectResolver::lexerModes($name, $target);
            foreach (SqlLexicalRules::distinctModes($statement->sql, $modes) as $mode) {
                $returning = SqlClauses::conflictInsertionPoint($statement->sql, $mode);
                if ($insert->returning !== null && $returning !== null) {
                    throw new \RuntimeException('returning attribute is not allowed when SQL already contains RETURNING');
                }
            }
        } catch (\RuntimeException $error) {
            throw new MappingException($error->getMessage() . " in '{$statement->id}'", previous: $error);
        }
    }

    private static function validateCreationColumns(MapperIr $mapper, UpsertIr $upsert): void
    {
        // Creation and edit columns can share the same actor or timestamp in VALUES.
        $forbidden = [];
        foreach ([
            'auditCreatedByColumn' => $mapper->getAuditCreatedByColumn(),
            'auditCreatedAtColumn' => $mapper->getAuditCreatedAtColumn(),
        ] as $role => $name) {
            if ($name === null) {
                continue;
            }
            $column = SqlIdentifiers::unqualifiedColumn($name);
            if ($upsert->updates($column)) {
                $forbidden[] = "{$role} '{$column}'";
            }
        }
        if ($forbidden !== []) {
            throw new \RuntimeException('Remove ' . implode(' and ', $forbidden) . ' from upsertUpdate');
        }
    }

    private static function validateTenant(StatementIr $statement, UpsertIr $upsert): void
    {
        if ($statement->tenantColumn === null && $statement->tenantParam === null) {
            return;
        }
        $column = SqlIdentifiers::unqualifiedColumn($statement->tenantColumn ?? '');
        if ($column === '' || $statement->tenantParam === null
            || ($statement->insert->policyValues[$column] ?? null) !== ':' . $statement->tenantParam) {
            throw new \RuntimeException("UPSERT must bind tenantColumn '{$column}' to tenantParam in VALUES");
        }
        if (!$upsert->explicitTarget) {
            throw new \RuntimeException(
                "Tenant scope '{$column}' cannot use upsert=\"mysql\": any unique index can select the row, "
                . 'even for a self-assignment. Use a tenant-scoped UPDATE and INSERT.'
            );
        }
        if ($upsert->updates($column)) {
            throw new \RuntimeException("Remove tenantColumn '{$column}' from upsertUpdate");
        }
        if (!$upsert->confinesWriteTo($column)) {
            throw new \RuntimeException("ON CONFLICT DO UPDATE requires tenantColumn '{$column}' in upsertConflict");
        }
    }
}
