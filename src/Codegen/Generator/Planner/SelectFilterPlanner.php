<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;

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
    public static function unconditionalClauses(StatementIr $statement, array $replacements): array
    {
        $clauses = [];
        foreach ($statement->getGlobalFilters() as $filter) {
            $clauses[] = SqlHelper::replaceParamKeys($filter, $replacements);
        }
        $column = $statement->getSoftDeleteColumn();
        if ($column !== null && $statement->getWithDeletedParam() === null) {
            $clauses[] = $column . ' IS NULL';
        }
        return $clauses;
    }
}
