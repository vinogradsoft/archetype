<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlClauses;
use Archetype\Codegen\Runtime\SqlLexer;
use Archetype\Codegen\Runtime\SqlParameters;
use Archetype\Codegen\Runtime\SqlScan;
use Archetype\Database\SqlDialect;

/** @internal Apply in this order at build time or emit the same operations after dynamic SQL. */
final readonly class SqlPolicyPlan
{
    /**
     * @param array<string, string> $insert
     * @param string[] $assignments
     * @param string[] $conditions
     */
    private function __construct(
        public array $insert = [],
        public array $assignments = [],
        public array $conditions = [],
        public ?string $returning = null,
    ) {}

    public static function needed(StatementIr $statement): bool
    {
        return $statement->getTenantParam() !== null || $statement->getGlobalFilters() !== []
            || ($statement->getSoftDeleteColumn() !== null && $statement->getWithDeletedParam() === null)
            || $statement->getInsertPolicyValues() !== [] || $statement->getAuditUpdateAssignments() !== []
            || $statement->getReturning() !== null;
    }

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
        if ($static || $policy->canFinishInsert($statement, $sql, $dialect)) {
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

    private function canFinishInsert(StatementIr $statement, string $sql, SqlDialect $dialect): bool
    {
        if ($this->returning === null || $this->insert !== [] || $statement->isDynamic()
            || $statement->getTextSubstitution() !== 'identifier'
        ) {
            return false;
        }
        // Balanced identifier lists inside parentheses cannot introduce a top-level clause.
        // Keep adjacent substitutions deferred too: an empty list could join two SQL tokens.
        if (preg_match('/[^\s(,]\$\{/', $sql) !== 0) {
            return false;
        }
        foreach (SqlLexer::scan($sql, SqlScan::Tokens, $dialect->lexerMode()) as $offset => $token) {
            if ($token === SqlLexer::AMBIGUOUS || ($token === '?' && $sql[$offset] === '$')) {
                return false;
            }
        }
        return true;
    }

    /** @param array<string, string> $keys */
    private static function writeAndTenant(StatementIr $statement, array $keys): self
    {
        $replace = static fn(string $sql): string => SqlParameters::replaceParamKeys($sql, $keys);
        if ($statement->getKind() === StatementIr::KIND_INSERT) {
            return new self(
                insert: array_map($replace, $statement->getInsertPolicyValues()),
                returning: $statement->getReturning(),
            );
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
            $sql = SqlClauses::applyInsertPolicy($sql, $this->insert, $dialect->lexerMode());
        }
        foreach ($this->assignments as $assignment) {
            $sql = SqlClauses::appendSetAssignment($sql, $assignment, $dialect->lexerMode());
        }
        foreach ($this->conditions as $condition) {
            $sql = SqlClauses::appendWhereClause($sql, $condition, $dialect->lexerMode());
        }
        // INSERT policies extend VALUES. Any static UPSERT clause is already part of the SQL.
        return $this->returning === null
            ? $sql
            : SqlClauses::appendReturningClause($sql, $this->returning, $dialect->lexerMode());
    }
}
