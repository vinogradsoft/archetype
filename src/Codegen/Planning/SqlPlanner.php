<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlLexer;
use Archetype\Codegen\Runtime\SqlLexicalRules;
use Archetype\Codegen\Runtime\SqlParameters;
use Archetype\Database\SqlDialect;

/** @internal Plan only selected profiles. No PHP variable or property access expressions here. */
final class SqlPlanner
{
    /**
     * @param array<string, ParameterBindingPlan> $bindings
     * @return array<string, SqlPlan>
     */
    public static function forMapper(MapperIr $mapper, array $bindings, ?SqlDialect $target): array
    {
        $plans = [];
        foreach ($mapper->getStatements() as $statement) {
            try {
                $plans[$statement->getId()] = self::plan(
                    $statement, $target, $bindings[$statement->getId()], $statement->getTextSubstitution() === 'raw',
                );
            } catch (\RuntimeException $error) {
                throw new StatementPlanException($statement, $error->getMessage() . " in '{$statement->getId()}'", $error);
            }
        }
        return $plans;
    }

    private static function plan(
        StatementIr|SelectKeyIr $query,
        ?SqlDialect $target,
        ParameterBindingPlan $inputs,
        bool $allowRaw,
    ): SqlPlan {
        $statement = $query instanceof StatementIr ? $query : null;
        $params = $query instanceof SelectKeyIr ? $query->getParams() : SqlParameterNames::sources($query);
        $locals = $statement?->getBindNames() ?? [];
        $keys = SqlParameterNames::allocate($locals === [] ? $params : [...$params, ...$locals]);
        $replacements = $keys === [] ? [] : SqlParameterNames::replacements($params, $keys);
        $key = $statement?->getSelectKey();
        $selectKey = $key !== null && $key->getSql() !== '' && $key->getKeyFromParam() === null
            ? self::plan($key, $target, $inputs, $allowRaw) : null;

        $upsert = $statement?->getUpsertDialect();
        $base = $target ?? ($upsert === 'mysql' ? SqlDialect::MySql : SqlDialect::PgSql);
        $grammar = SqlGrammar::forDialect($base);
        $sensitive = self::sensitiveDialects($query);
        $raw = $allowRaw && self::acceptsSql($query);
        $primary = self::variant(
            $query, $params, $keys, $replacements, $inputs, $base,
            $sensitive !== [] || $upsert !== null, $raw, $target !== null,
        );
        if ($target !== null && $statement !== null) {
            $static = $primary->nodes === null && $primary->textParams === [];
            $grammar->assertCompatible($statement, $static ? $primary->sql : null);
        }
        $alternatives = [];
        if ($target === null) {
            foreach ($sensitive as $dialect) {
                if ($dialect === $base || ($upsert !== null && SqlGrammar::forDialect($dialect)->upsert !== $upsert)) {
                    continue;
                }
                $variant = self::variant($query, $params, $keys, $replacements, $inputs, $dialect, true, $raw, false);
                if ($variant != $primary) {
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
        if ($query->getTextParams() !== []) {
            return true;
        }
        // A foreach item may be the only text substitution, invisible in the method signature.
        if ($query instanceof StatementIr && $query->isDynamic()) {
            foreach (SqlTree::textNodes($query->getSqlNodes() ?? []) as $node) {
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
        $sql = $query->getSql();
        $mysql = SqlLexicalRules::variesOnMySql($sql);
        $sqlite = SqlLexicalRules::variesOnSqlite($sql);
        if ($query instanceof StatementIr) {
            foreach ($query->getGlobalFilters() as $filter) {
                $mysql = $mysql || SqlLexicalRules::variesOnMySql($filter);
                $sqlite = $sqlite || SqlLexicalRules::variesOnSqlite($filter);
            }
            if ($query->isDynamic()) {
                foreach (SqlTree::textNodes($query->getSqlNodes() ?? []) as $node) {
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
        SqlDialect $dialect,
        bool $specialize,
        bool $raw,
        bool $fixed,
    ): SqlVariant {
        $statement = $query instanceof StatementIr ? $query : null;
        $nodes = $statement?->getSqlNodes();
        $sql = $query->getSql();
        $textParams = $query->getTextParams();
        if ($specialize && $nodes !== null) {
            $nodes = (new SqlFragmentPlanner($dialect))->specialize($nodes);
            $textParams = [];
        } elseif ($specialize) {
            $sql = SqlGrammar::specializeSql($sql, $dialect);
            $textParams = SqlParameterNames::textInputs($sql, $textParams, $dialect);
        }
        if ($replacements !== []) {
            $sql = SqlParameters::replaceParamKeys($sql, $replacements, $dialect->lexerMode());
        }
        if ($nodes !== null) {
            // Dynamic inputs are bound by their text nodes. Only policy inputs are unconditional.
            $params = [];
        }
        $deferred = null;
        $filters = [];
        if ($statement !== null && ($statement->getTenantParam() !== null || $statement->getGlobalFilters() !== []
            || $statement->getSoftDeleteColumn() !== null || $statement->getInsertPolicyValues() !== []
            || $statement->getAuditUpdateAssignments() !== [])) {
            [$sql, $deferred, $filters] = SqlPolicyPlan::prepare(
                $statement, $sql, $replacements, $dialect, $nodes === null && $textParams === [],
            );
            if ($nodes !== null) {
                $params = [...$statement->getGlobalFilterParams(), ...$statement->getAuditBindParams()];
                if ($statement->getTenantParam() !== null) {
                    $params[] = $statement->getTenantParam();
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
        $runtime = $statement?->hasRuntimeSelectOptions() || $statement?->getReturning() !== null;
        if ($raw && $fixed) {
            $mode = $dialect->lexerMode();
        } elseif (($specialize || ($fixed && $dialect === SqlDialect::PgSql))
            && ($nodes !== null || $textParams !== [] || $deferred !== null || $filters !== [] || $runtime)
        ) {
            $mode = self::runtimeMode($dialect, $sql, $nodes, $deferred, $filters);
        }
        $fields = $nodes !== null ? FieldSetPlanner::plan($statement, $inputs, $nodes, $dialect) : null;
        $checkRaw = $raw && !$fixed && ($deferred !== null || $runtime);
        return new SqlVariant($sql, $bindings, $textParams, $nodes, $deferred, $filters, $mode, $fields, $checkRaw);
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
