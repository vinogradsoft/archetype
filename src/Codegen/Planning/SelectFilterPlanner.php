<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlParameters;
use Archetype\Database\SqlDialect;

/** @internal Global filters follow the tenant condition and precede the optional scope. */
final class SelectFilterPlanner
{
    public static function canPrecompute(StatementIr $statement): bool
    {
        return $statement->getKind() === StatementIr::KIND_SELECT
            && !$statement->isDynamic()
            && $statement->getTextParams() === []
            && $statement->getWithDeletedParam() === null
            && $statement->getPolicyScopeParam() === null;
    }

    /**
     * @param array<string, string> $replacements
     * @return list<string>
     */
    public static function unconditionalClauses(StatementIr $statement, array $replacements, SqlDialect $dialect): array
    {
        $clauses = [];
        foreach ($statement->getGlobalFilters() as $filter) {
            $filter = trim(SqlGrammar::specializeSql($filter, $dialect));
            if ($filter === '') {
                throw new \RuntimeException("Empty globalFilter for '{$statement->getId()}' with {$dialect->value} comments");
            }
            $clauses[] = SqlParameters::replaceParamKeys($filter, $replacements, $dialect->lexerMode());
        }
        $column = $statement->getSoftDeleteColumn();
        if ($column !== null && $statement->getWithDeletedParam() === null) {
            $clauses[] = $column . ' IS NULL';
        }
        return $clauses;
    }
}
