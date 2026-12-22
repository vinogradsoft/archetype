<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\AmbiguousSqlException;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;

/** @internal Plan only selected profiles. No PHP variable or property access expressions here. */
final class SqlPlanner
{
    public static function forStatement(StatementIr $statement, ParameterBindingPlan $bindings, ?SqlDialect $target): SqlPlan
    {
        try {
            return self::plan($statement, $target, $bindings, $statement->textSubstitution === 'raw');
        } catch (\RuntimeException $error) {
            $message = $error->getMessage() . " in '{$statement->id}'";
            if ($target === null && $error instanceof AmbiguousSqlException) {
                $message .= '. In auto mode the compiler checks every applicable dialect.';
                $message .= $error->dialect === 'sqlite'
                    ? ' For PostgreSQL syntax such as array slices, use --dialect pg'
                    : ' Check the SQL or select the intended database with --dialect';
            }
            throw new StatementPlanException($statement, $message, $error);
        }
    }

    private static function plan(
        StatementIr|SelectKeyIr $query,
        ?SqlDialect $target,
        ParameterBindingPlan $inputs,
        bool $allowRaw,
    ): SqlPlan {
        $statement = $query instanceof StatementIr ? $query : null;
        $params = $query instanceof SelectKeyIr ? $query->inputs->params : SqlParameterNames::sources($query);
        $locals = $statement?->inputs->bindNames ?? [];
        $keys = SqlParameterNames::allocate($locals === [] ? $params : [...$params, ...$locals]);
        $replacements = $keys === [] ? [] : SqlParameterNames::replacements($params, $keys);
        $key = $statement?->insert?->selectKey;
        $selectKey = $key !== null && $key->sql !== '' && $key->keyFromParam === null
            ? self::plan($key, $target, $inputs, $allowRaw) : null;

        $upsert = $statement?->insert?->upsertDialect;
        $base = $target ?? ($upsert === 'mysql' ? SqlDialect::MySql : SqlDialect::PgSql);
        $grammar = SqlGrammar::forDialect($base);
        $sensitive = self::sensitiveDialects($query);
        $raw = $allowRaw && self::acceptsSql($query);
        $primary = self::variant(
            $query, $params, $keys, $replacements, $inputs, $grammar,
            $sensitive !== [] || $upsert !== null, $raw, $target !== null,
        );
        if ($target !== null && $statement !== null) {
            $static = $primary->nodes === null && $primary->textParams === [];
            $grammar->assertCompatible($statement, $static ? $primary->sql : null);
        }
        $alternatives = [];
        if ($target === null) {
            foreach ($sensitive as $dialect) {
                if ($dialect === $base) {
                    continue;
                }
                $alternative = SqlGrammar::forDialect($dialect);
                if ($upsert !== null && $alternative->upsert->name !== $upsert) {
                    continue;
                }
                $variant = self::variant($query, $params, $keys, $replacements, $inputs, $alternative, true, $raw, false);
                if (!$variant->sameAs($primary)) {
                    $alternatives[$dialect->lexerMode()] = $variant;
                }
            }
        }
        $lock = $statement === null ? null : $grammar->lockClause($statement);
        $overrides = [];
        if ($target === null && $statement !== null && $lock !== null) {
            foreach (SqlDialect::cases() as $dialect) {
                $clause = SqlGrammar::forDialect($dialect)->lockClause($statement);
                if ($clause !== null && $clause !== $lock) {
                    $overrides[$dialect->value] = $clause;
                }
            }
        }
        return new SqlPlan($keys, $primary, $alternatives, $selectKey, $lock, $overrides, $raw && $target === null);
    }

    private static function acceptsSql(StatementIr|SelectKeyIr $query): bool
    {
        if ($query->inputs->textParams !== []) {
            return true;
        }
        // A foreach item may be the only text substitution, invisible in the method signature.
        if ($query instanceof StatementIr && $query->isDynamic()) {
            foreach (SqlTree::textNodes($query->sqlNodes ?? []) as $node) {
                if ($node->getTextParams() !== []) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<SqlDialect> One representative per distinct lexical interpretation. */
    private static function sensitiveDialects(StatementIr|SelectKeyIr $query): array
    {
        $sql = $query->sql;
        $mysql = SqlLexicalRules::variesOnMySql($sql);
        $sqlite = SqlLexicalRules::variesOnSqlite($sql);
        if ($query instanceof StatementIr) {
            foreach ($query->select->globalFilters ?? [] as $filter) {
                $mysql = $mysql || SqlLexicalRules::variesOnMySql($filter);
                $sqlite = $sqlite || SqlLexicalRules::variesOnSqlite($filter);
            }
            if ($query->isDynamic()) {
                foreach (SqlTree::textNodes($query->sqlNodes ?? []) as $node) {
                    $mysql = $mysql || SqlLexicalRules::variesOnMySql($node->getSql());
                    $sqlite = $sqlite || SqlLexicalRules::variesOnSqlite($node->getSql());
                }
            }
        }
        $choices = [];
        if ($mysql) {
            $choices[] = SqlDialect::MySql;
        }
        if ($sqlite) {
            $choices[] = SqlDialect::Sqlite;
        }
        return $choices;
    }

    /**
     * @param string[] $params
     * @param array<string, string> $keys
     * @param array<string, string> $replacements
     */
    private static function variant(
        StatementIr|SelectKeyIr $query,
        array $params,
        array $keys,
        array $replacements,
        ParameterBindingPlan $inputs,
        SqlGrammar $grammar,
        bool $specialize,
        bool $raw,
        bool $fixed,
    ): SqlVariant {
        $dialect = $grammar->dialect;
        $statement = $query instanceof StatementIr ? $query : null;
        $nodes = $statement?->sqlNodes;
        $sql = $query->sql;
        $textParams = $query->inputs->textParams;
        $fragments = [];
        if ($nodes !== null && ($specialize || $inputs->locals !== [] || $statement->textSubstitution !== null)) {
            $planner = new SqlFragmentPlanner($dialect, $inputs, $keys, $specialize);
            $nodes = $planner->specialize($nodes);
            $fragments = $planner->fragments;
        }
        if ($specialize && $nodes !== null) {
            $textParams = [];
        } elseif ($specialize) {
            $sql = SqlGrammar::specializeSql($sql, $dialect);
            $textParams = SqlParameterNames::textInputs($sql, $textParams, $dialect);
        }
        if ($replacements !== []) {
            $sql = SqlParameters::replaceParamKeys($sql, $replacements, $dialect->lexerMode());
        }
        $insert = $statement?->insert;
        if ($insert !== null && $insert->upsertConflictColumns !== []) {
            $mode = $dialect->lexerMode();
            $sql = SqlClauses::appendConflictClause(
                SqlFragments::normalizeSql($sql, $mode),
                $grammar->upsert->clause($insert->upsertConflictColumns, $insert->upsertUpdateColumns),
                $mode,
            );
        }
        if ($nodes !== null) {
            // Dynamic inputs are bound by their text nodes. Only policy inputs are unconditional.
            $params = [];
        }
        $deferred = null;
        $filters = [];
        if ($statement !== null && SqlPolicyPlan::needed($statement)) {
            [$sql, $deferred, $filters] = SqlPolicyPlan::prepare(
                $statement, $sql, $replacements, $dialect, $nodes === null && $textParams === [],
            );
            if ($nodes !== null) {
                $params = $statement->select->globalFilterParams ?? [];
                if ($statement->write?->auditActorParam !== null) {
                    $params[] = $statement->write->auditActorParam;
                }
                if ($statement->tenantParam !== null) {
                    $params[] = $statement->tenantParam;
                }
            }
        }

        if ($nodes === null && $replacements === []) {
            $bindings = $keys;
        } else {
            $bindings = [];
            foreach ($params as $param) {
                $bindings[$keys[$param]] = $param;
            }
        }
        if ($specialize && $bindings !== []) {
            // Implicit policy inputs can be the only surviving use of a parameter.
            $active = SqlParameterNames::paths($sql, $dialect);
            if ($deferred !== null) {
                foreach ([$deferred->insert, $deferred->assignments, $deferred->conditions] as $clauses) {
                    foreach ($clauses as $clause) {
                        $active += SqlParameterNames::paths($clause, $dialect);
                    }
                }
            }
            foreach ($filters as $filter) {
                $active += SqlParameterNames::paths($filter, $dialect);
            }
            $bindings = array_intersect_key($bindings, $active);
        }
        $mode = 'portable';
        $runtime = $statement?->select?->hasRuntimeOptions();
        if ($raw && $fixed) {
            $mode = $dialect->lexerMode();
        } elseif (($specialize || ($fixed && $dialect === SqlDialect::PgSql))
            && ($nodes !== null || $textParams !== [] || $deferred !== null || $filters !== [] || $runtime)
        ) {
            $mode = self::runtimeMode($dialect, $sql, $nodes, $deferred, $filters);
        }
        $fields = $nodes !== null ? FieldSetPlanner::plan($statement, $inputs, $nodes, $dialect) : null;
        $checkRaw = $raw && !$fixed && ($deferred !== null || $runtime);
        $requireWhere = $nodes !== null && in_array($statement->kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)
            && self::hasWhere($nodes);
        return new SqlVariant(
            $sql, $bindings, $textParams, $nodes, $deferred, $filters, $mode, $fields, $checkRaw, $requireWhere,
            $fragments, $nodes === null && $textParams !== [] ? new SqlTextFragment([$sql], $dialect) : null,
        );
    }

    /** @param SqlNode[] $nodes */
    private static function hasWhere(array $nodes): bool
    {
        foreach (SqlTree::nodes($nodes) as $node) {
            if ($node instanceof SqlWhereNode
                || ($node instanceof SqlTrimNode && strcasecmp(trim($node->getPrefix() ?? ''), 'WHERE') === 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Runtime SQL needs a dialect only if a protected span remains in a fragment.
     * @param SqlNode[]|null $nodes
     * @param list<string> $filters
     * @return 'portable'|'standard'|'mysql'|'sqlite'
     */
    private static function runtimeMode(
        SqlDialect $dialect,
        string $sql,
        ?array $nodes,
        ?SqlPolicyPlan $deferred,
        array $filters,
    ): string {
        $mode = $dialect->lexerMode();
        $sensitive = match ($mode) {
            'standard' => static fn(string $part): bool => SqlLexer::nestedCommentOffset($part) !== null,
            'mysql' => SqlLexicalRules::hasBackslashQuotes(...),
            'sqlite' => SqlLexicalRules::variesOnSqlite(...),
        };
        if ($sensitive($sql) || array_any($filters, $sensitive)
            || ($deferred !== null && array_any($deferred->conditions, $sensitive))
        ) {
            return $mode;
        }
        if ($nodes !== null) {
            foreach (SqlTree::textNodes($nodes) as $node) {
                if ($sensitive($node->getSql())) {
                    return $mode;
                }
            }
        }
        return 'portable';
    }
}
