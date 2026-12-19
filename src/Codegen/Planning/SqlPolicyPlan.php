<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Codegen\Runtime\SqlParameters;
use Archetype\Database\SqlDialect;

/** @internal Apply in this order at build time or emit the same operations after dynamic SQL. */
final readonly class SqlPolicyPlan
{
    /**
     * @param array<string, string> $insert
     * @param string[] $assignments
     * @param string[] $conditions
     */
    public function __construct(
        public array $insert = [],
        public array $assignments = [],
        public array $conditions = [],
    ) {}

    /**
     * @param array<string, string> $keys
     * @return array{string, ?self, list<string>} SQL, deferred policy and filters before an optional scope.
     */
    public static function prepare(
        StatementIr $statement,
        string $sql,
        array $keys,
        SqlDialect $dialect,
        bool $static,
    ): array {
        $policy = self::writeAndTenant($statement, $keys);
        $filters = SelectFilterPlanner::unconditionalClauses($statement, $keys, $dialect);
        if ($static) {
            $sql = $policy->apply($sql, $dialect);
            if (SelectFilterPlanner::canPrecompute($statement)) {
                foreach ($filters as $filter) {
                    $sql = SqlClauses::appendWhereClause($sql, $filter, $dialect->lexerMode());
                }
                $filters = [];
            }
            return [$sql, null, $filters];
        }

        if ($filters === []) {
            return [$sql, $policy, []];
        }
        // Group fixed predicates now. Locate WHERE and the trailing clauses only
        // once after a dynamic SELECT body or a text substitution becomes known.
        $conditions = [...$policy->conditions, ...$filters];
        $predicate = count($conditions) === 1 ? $conditions[0] : SqlClauses::joinConditions($conditions, $dialect->lexerMode());
        return [$sql, new self(conditions: [$predicate]), []];
    }

    /** @param array<string, string> $keys */
    private static function writeAndTenant(StatementIr $statement, array $keys): self
    {
        $replace = static fn(string $sql): string => SqlParameters::replaceParamKeys($sql, $keys);
        if ($statement->getKind() === StatementIr::KIND_INSERT) {
            return new self(insert: array_map($replace, $statement->getInsertPolicyValues()));
        }
        $column = $statement->getTenantColumn();
        $param = $statement->getTenantParam();
        return new self(
            assignments: array_map($replace, $statement->getAuditUpdateAssignments()),
            conditions: $column !== null && $param !== null ? [$column . ' = :' . ($keys[$param] ?? $param)] : [],
        );
    }

    private function apply(string $sql, SqlDialect $dialect): string
    {
        if ($this->insert !== []) {
            return SqlClauses::applyInsertPolicy($sql, $this->insert, $dialect->lexerMode());
        }
        foreach ($this->assignments as $assignment) {
            $sql = SqlClauses::appendSetAssignment($sql, $assignment, $dialect->lexerMode());
        }
        foreach ($this->conditions as $condition) {
            $sql = SqlClauses::appendWhereClause($sql, $condition, $dialect->lexerMode());
        }
        return $sql;
    }
}
