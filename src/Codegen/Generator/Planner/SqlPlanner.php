<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Dialect\SqlDialect;
use Archetype\Codegen\Dialect\SqlTarget;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Runtime\SqlHelper;
use Archetype\Codegen\Runtime\SqlLexer;

/** @internal Plan only selected profiles. No PHP variable or property access expressions here. */
final class SqlPlanner
{
    /** @return array<string, SqlPlan> */
    public static function forMapper(MapperIr $mapper, ?SqlTarget $target = null): array
    {
        $plans = [];
        foreach ($mapper->getStatements() as $statement) {
            try {
                $plans[$statement->getId()] = self::plan($statement, $target);
            } catch (\RuntimeException $error) {
                throw new StatementPlanException($statement, $error->getMessage() . " in '{$statement->getId()}'", $error);
            }
        }
        return $plans;
    }

    public static function plan(StatementIr|SelectKeyIr $query, ?SqlTarget $target = null): SqlPlan
    {
        $statement = $query instanceof StatementIr ? $query : null;
        $params = $query instanceof SelectKeyIr ? $query->getParams() : SqlParameterNames::sources($query);
        $locals = $statement?->getBindNames() ?? [];
        $keys = SqlParameterNames::allocate($locals === [] ? $params : [...$params, ...$locals]);
        $replacements = $keys === [] ? [] : SqlParameterNames::replacements($params, $keys);
        $key = $statement?->getSelectKey();
        $selectKey = $key !== null && $key->getSql() !== '' && $key->getKeyFromParam() === null
            ? self::plan($key, $target) : null;

        $upsert = $statement?->getUpsertDialect();
        $filters = $statement?->getGlobalFilters() ?? [];
        $ambiguous = $upsert === null && (self::mayVary($query->getSql())
            || ($filters !== [] && array_any($filters, self::mayVary(...)))
            || ($statement?->isDynamic() && self::dynamicMayVary($statement->getSqlNodes() ?? [])));
        $base = $target?->syntax() ?? ($upsert === 'mysql' ? SqlDialect::MySql : SqlDialect::Standard);
        $variant = self::variant($query, $params, $keys, $replacements, $base, $ambiguous || $upsert !== null);
        if ($target !== null && $statement !== null) {
            $static = $variant->nodes === null && $variant->textParams === [];
            $target->assertCompatible($statement, $static ? $variant->sql : null);
        }
        $mysql = $target === null && $ambiguous
            ? self::variant($query, $params, $keys, $replacements, SqlDialect::MySql, true) : null;
        $lock = $statement !== null ? $base->lockClause($statement) : null;
        $share = $target === null && $statement?->getLockMode() === StatementIr::LOCK_SHARE
            ? SqlDialect::MariaDb->lockClause($statement) : null;
        return new SqlPlan($keys, $variant, $mysql == $variant ? null : $mysql, $selectKey, $lock, $share);
    }

    /** @param SqlNode[] $nodes */
    private static function dynamicMayVary(array $nodes): bool
    {
        foreach (SqlTree::textNodes($nodes) as $node) {
            if (self::mayVary($node->getSql())) {
                return true;
            }
        }
        return false;
    }

    private static function mayVary(string $sql): bool
    {
        return str_contains($sql, '--') || str_contains($sql, '#') || SqlLexer::hasBackslashQuotes($sql)
            || (str_contains($sql, '$') && preg_match('/\$(?:[a-zA-Z_]\w*)?\$/', $sql) === 1);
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
        SqlDialect $dialect,
        bool $specialize,
    ): SqlVariant {
        $statement = $query instanceof StatementIr ? $query : null;
        $nodes = $statement?->getSqlNodes();
        $sql = $query->getSql();
        $textParams = $query->getTextParams();
        if ($specialize && $nodes !== null) {
            $nodes = (new SqlFragmentPlanner($dialect))->specialize($nodes);
            $textParams = [];
        } elseif ($specialize) {
            $sql = $dialect->specializeSql($sql);
            $textParams = SqlParameterNames::textInputs($sql, $textParams, $dialect);
        }
        if ($replacements !== []) {
            $sql = SqlHelper::replaceParamKeys($sql, $replacements, $dialect->lexerMode());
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
        $mysqlEscapes = $specialize && $dialect->lexerMode() === 'mysql'
            && ($nodes !== null || $textParams !== [] || $deferred !== null || $filters !== []
                || $statement?->hasRuntimeSelectOptions())
            && self::requiresMysqlEscapes($sql, $nodes, $deferred, $filters);
        return new SqlVariant($sql, $bindings, $textParams, $nodes, $deferred, $filters, $mysqlEscapes);
    }

    /**
     * Only ask generated helpers to use MySQL rules for fragments containing an escaped quote.
     * @param SqlNode[]|null $nodes
     * @param list<string> $filters
     */
    private static function requiresMysqlEscapes(
        string $sql,
        ?array $nodes,
        ?SqlPolicyPlan $deferred,
        array $filters,
    ): bool {
        if ($deferred !== null && array_any($deferred->conditions, SqlLexer::hasBackslashQuotes(...))) {
            return true;
        }
        if (SqlLexer::hasBackslashQuotes($sql) || array_any($filters, SqlLexer::hasBackslashQuotes(...))) {
            return true;
        }
        if ($nodes !== null) {
            foreach (SqlTree::textNodes($nodes) as $node) {
                if (SqlLexer::hasBackslashQuotes($node->getSql())) {
                    return true;
                }
            }
        }
        return false;
    }
}
