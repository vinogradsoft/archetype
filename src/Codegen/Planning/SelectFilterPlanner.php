<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlParameters;

/** @internal Global filters follow the tenant condition and precede the optional scope. */
final class SelectFilterPlanner
{
    public static function canPrecompute(StatementIr $statement): bool
    {
        return $statement->kind === StatementIr::KIND_SELECT
            && !$statement->isDynamic()
            && $statement->inputs->textParams === []
            && $statement->select?->withDeletedParam === null
            && $statement->select?->policyScopeParam === null;
    }

    /**
     * @param array<string, string> $replacements
     * @return list<string>
     */
    public static function unconditionalClauses(StatementIr $statement, array $replacements, SqlDialect $dialect): array
    {
        $clauses = [];
        foreach ($statement->select->globalFilters ?? [] as $filter) {
            $filter = trim(SqlGrammar::specializeSql($filter, $dialect));
            if ($filter === '') {
                throw new \RuntimeException("Empty globalFilter for '{$statement->id}' with {$dialect->value} comments");
            }
            $clauses[] = SqlParameters::replaceParamKeys($filter, $replacements, $dialect->lexerMode());
        }
        $column = $statement->select?->softDeleteColumn;
        if ($column !== null && $statement->select->withDeletedParam === null) {
            $clauses[] = $column . ' IS NULL';
        }
        return $clauses;
    }
}
