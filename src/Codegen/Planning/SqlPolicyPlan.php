<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;

/** @internal Apply in this order at build time or emit the same operations after dynamic SQL. */
final readonly class SqlPolicyPlan
{
    /**
     * @param array<string, string> $insert
     * @param string[] $assignments
     */
    private function __construct(
        public array $insert = [],
        public array $assignments = [],
        public ?string $predicate = null,
        public ?string $returning = null,
    ) {}

    public static function needed(StatementIr $statement): bool
    {
        return $statement->tenantParam !== null || ($statement->select->globalFilters ?? []) !== []
            || ($statement->select?->softDeleteColumn !== null && $statement->select->withDeletedParam === null)
            || ($statement->insert->policyValues ?? []) !== [] || ($statement->update->auditAssignments ?? []) !== []
            || $statement->insert?->returning !== null;
    }

    /**
     * @param array<string, string> $keys
     * @return array{string, ?self} SQL and the policy that still needs the assembled statement.
     */
    public static function prepare(
        StatementIr $statement,
        string $sql,
        array $keys,
        SqlDialect $dialect,
        bool $static,
    ): array {
        $policy = self::forStatement($statement, $keys, $dialect);
        if ($static || $policy->canFinishInsert($statement, $sql, $dialect)) {
            return [$policy->apply($sql, $dialect), null];
        }
        return [$sql, $policy];
    }

    private function canFinishInsert(StatementIr $statement, string $sql, SqlDialect $dialect): bool
    {
        if ($this->returning === null || $this->insert !== [] || $statement->isDynamic()
            || $statement->textSubstitution !== 'identifier'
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
    private static function forStatement(StatementIr $statement, array $keys, SqlDialect $dialect): self
    {
        $replace = static fn(string $sql): string => SqlParameters::replaceParamKeys($sql, $keys);
        if ($statement->kind === StatementIr::KIND_INSERT) {
            return new self(
                insert: array_map($replace, $statement->insert->policyValues),
                returning: $statement->insert?->returning,
            );
        }
        $column = $statement->tenantColumn;
        $param = $statement->tenantParam;
        $conditions = $column !== null && $param !== null ? [$column . ' = :' . ($keys[$param] ?? $param)] : [];
        // Optional soft deletion and provider scopes always follow the fixed predicates.
        // Locate WHERE only once, even when the body must be assembled at runtime.
        foreach ($statement->select->globalFilters ?? [] as $filter) {
            $filter = trim(SqlGrammar::specializeSql($filter, $dialect));
            if ($filter === '') {
                throw new \RuntimeException("Empty globalFilter for '{$statement->id}' with {$dialect->value} comments");
            }
            $conditions[] = SqlParameters::replaceParamKeys($filter, $keys, $dialect->lexerMode());
        }
        $deleted = $statement->select?->softDeleteColumn;
        if ($deleted !== null && $statement->select->withDeletedParam === null) {
            $conditions[] = $deleted . ' IS NULL';
        }
        return new self(
            assignments: array_map($replace, $statement->update->auditAssignments ?? []),
            predicate: $conditions === [] ? null : SqlClauses::joinConditions($conditions, $dialect->lexerMode()),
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
        if ($this->predicate !== null) {
            $sql = SqlClauses::appendConjunct($sql, $this->predicate, $dialect->lexerMode());
        }
        // INSERT policies extend VALUES. Any static UPSERT clause is already part of the SQL.
        return $this->returning === null
            ? $sql
            : SqlClauses::appendReturningClause($sql, $this->returning, $dialect->lexerMode());
    }
}
