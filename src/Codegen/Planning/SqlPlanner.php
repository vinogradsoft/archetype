<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\SqlTree;
use Archetype\Codegen\Dialect\SqlGrammar;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\Sql\SqlForeachNode;
use Archetype\Codegen\Ir\Sql\SqlNode;
use Archetype\Codegen\Ir\Sql\SqlTextNode;
use Archetype\Codegen\Ir\Sql\SqlTrimNode;
use Archetype\Codegen\Ir\Sql\SqlWhereNode;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Sql\AmbiguousSqlException;
use Archetype\Sql\SqlBoundaries;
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
        $key = $statement->insert?->selectKey;
        $selectKey = $key !== null && $key->sql !== '' && $key->keyFromParam === null
            ? self::selectKey($statement, $key, $target, $bindings) : null;
        try {
            $plan = self::plan($statement, $target, $bindings, $selectKey);
            if ($target !== null) {
                $primary = $plan->primary;
                $static = $primary->nodes === null && $primary->textParams === [];
                SqlGrammar::forDialect($target)->assertCompatible($statement, $static ? $primary->sql : null);
            }
            return $plan;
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

    private static function selectKey(
        StatementIr $insert,
        SelectKeyIr $key,
        ?SqlDialect $target,
        ParameterBindingPlan $inputs,
    ): SqlPlan {
        try {
            // Share the SELECT planner, but neither the INSERT's values nor another method's read options.
            $read = new StatementIr(
                StatementIr::KIND_SELECT, $insert->id, $key->sql, $insert->client,
                select: $key->scope, inputs: $key->inputs, textSubstitution: $insert->textSubstitution,
                tenantColumn: $key->scope === null ? null : $insert->tenantColumn,
                tenantParam: $key->scope === null ? null : $insert->tenantParam,
            );
            return self::plan($read, $target, $inputs, null);
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            throw new StatementPlanException(
                $insert, "Invalid selectKey for insert '{$insert->id}': " . $error->getMessage()
                . '. Use a single-table SELECT, keyFromParam, returning or the driver key.', $error,
            );
        }
    }

    private static function plan(
        StatementIr $statement,
        ?SqlDialect $target,
        ParameterBindingPlan $inputs,
        ?SqlPlan $selectKey,
    ): SqlPlan {
        $params = SqlParameterNames::sources($statement);
        $locals = $statement->inputs->bindNames;
        $keys = SqlParameterNames::allocate($locals === [] ? $params : [...$params, ...$locals]);
        $replacements = $keys === [] ? [] : SqlParameterNames::replacements($params, $keys);
        $upsert = $statement->insert?->upsert?->dialect;
        $base = $target ?? ($upsert === 'mysql' ? SqlDialect::MySql : SqlDialect::PgSql);
        $grammar = SqlGrammar::forDialect($base);
        [$sensitive, $runtimeSyntax] = self::syntax($statement);
        $mysqlPolicy = ($target === null || $target->lexerMode() === 'mysql') && $upsert !== 'pg' && $statement->hasSqlPolicy();
        $checkQuotes = $mysqlPolicy && ($runtimeSyntax || self::canAssembleBackslash($statement));
        $runtimeSyntax = $runtimeSyntax || $checkQuotes;
        $primary = self::variant(
            $statement, $params, $keys, $replacements, $inputs, $grammar,
            $sensitive !== [] || $upsert !== null, $runtimeSyntax, $target !== null,
        );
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
                $variant = self::variant($statement, $params, $keys, $replacements, $inputs, $alternative, true, $runtimeSyntax, false);
                if (!$variant->sameAs($primary)) {
                    $alternatives[$dialect->lexerMode()] = $variant;
                }
            }
        }
        if ($mysqlPolicy) {
            // The MySQL variant can share the primary SQL. Check the actual result of
            // comment removal, placeholder rewriting and policy composition as well.
            $mysql = $alternatives['mysql'] ?? $primary;
            SqlBoundaries::assertMySqlPolicyQuotes($mysql->sql, $statement->id);
            if ($mysql->deferred?->predicate !== null) {
                SqlBoundaries::assertMySqlPolicyQuotes($mysql->deferred->predicate, $statement->id);
            }
        }
        $lock = $grammar->lockClause($statement);
        $overrides = [];
        if ($target === null && $lock !== null) {
            foreach (SqlDialect::cases() as $dialect) {
                $clause = SqlGrammar::forDialect($dialect)->lockClause($statement);
                if ($clause !== null && $clause !== $lock) {
                    $overrides[$dialect->value] = $clause;
                }
            }
        }
        $useClientSyntax = $runtimeSyntax && $target === null;
        // A client without a dialect uses the primary variant. Check its fixed SQL once, including
        // the predicate appended after a dynamic body. The actual body and provider arrive separately.
        $requiresClientDialect = $useClientSyntax && $statement->select?->policyScopeParam !== null
            && !SqlBoundaries::isPortable($primary->isLiteral() ? $primary->sql : ($primary->deferred->predicate ?? ''));
        return new SqlPlan(
            $keys, $primary, $alternatives, $selectKey, $lock, $overrides, $useClientSyntax, $requiresClientDialect, $checkQuotes,
        );
    }

    private static function canAssembleBackslash(StatementIr $statement): bool
    {
        if (!$statement->isDynamic()) {
            return $statement->inputs->textParams !== [] && str_contains($statement->sql, '\\');
        }
        // A delimiter and a backslash can come from different nodes, including loop separators.
        foreach (SqlTree::nodes($statement->sqlNodes ?? []) as $node) {
            if (($node instanceof SqlTextNode && str_contains($node->getSql(), '\\'))
                || ($node instanceof SqlTrimNode && str_contains($node->getPrefix() . $node->getSuffix(), '\\'))
                || ($node instanceof SqlForeachNode && str_contains($node->getOpen() . $node->getSeparator() . $node->getClose(), '\\'))) {
                return true;
            }
        }
        return false;
    }

    /** @return \Generator<int, string> */
    private static function sqlParts(StatementIr $query): \Generator
    {
        if ($query->sql !== '') {
            yield $query->sql;
        }
        yield from $query->select->globalFilters ?? [];
        if ($query->isDynamic()) {
            foreach (SqlTree::textNodes($query->sqlNodes ?? []) as $node) {
                yield $node->getSql();
            }
        }
    }

    /**
     * @return array{list<SqlDialect>, bool} Distinct syntax to compile and whether the final SQL needs a known dialect.
     */
    private static function syntax(StatementIr $query): array
    {
        $mysql = $sqlite = false;
        // Neither a provider's predicate nor raw substitutions (including foreach locals)
        // can be classified from the mapper text.
        $hasText = $query->inputs->hasText || $query->inputs->textParams !== [];
        $runtime = $query->select?->policyScopeParam !== null || ($query->textSubstitution === 'raw' && $hasText);
        $compose = $query->isDynamic() || $hasText || $query->select?->hasRuntimeOptions();
        foreach (self::sqlParts($query) as $sql) {
            $mysql = $mysql || SqlLexicalRules::variesOnMySql($sql);
            $sqlite = $sqlite || SqlLexicalRules::variesOnSqlite($sql);
            // A conditional block can disappear. Check the actual SQL with the client's rules.
            $runtime = $runtime || ($compose && $mysql && SqlLexer::hasExecutableComment($sql));
        }
        $choices = [];
        if ($mysql) {
            $choices[] = SqlDialect::MySql;
        }
        if ($sqlite) {
            $choices[] = SqlDialect::Sqlite;
        }
        return [$choices, $runtime];
    }

    /**
     * @param string[] $params
     * @param array<string, string> $keys
     * @param array<string, string> $replacements
     */
    private static function variant(
        StatementIr $statement,
        array $params,
        array $keys,
        array $replacements,
        ParameterBindingPlan $inputs,
        SqlGrammar $grammar,
        bool $specialize,
        bool $runtimeSyntax,
        bool $fixed,
    ): SqlVariant {
        $dialect = $grammar->dialect;
        $nodes = $statement->sqlNodes;
        $sql = $statement->sql;
        $textParams = $statement->inputs->textParams;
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
        $upsert = $statement->insert?->upsert;
        if ($upsert !== null) {
            $mode = $dialect->lexerMode();
            $sql = SqlClauses::appendConflictClause(
                SqlFragments::normalizeSql($sql, $mode),
                $grammar->upsert->clause($upsert),
                $mode,
            );
        }
        if ($nodes !== null) {
            // Dynamic inputs are bound by their text nodes. Only policy inputs are unconditional.
            $params = [];
        }
        $deferred = null;
        if (SqlPolicyPlan::needed($statement)) {
            [$sql, $deferred] = SqlPolicyPlan::prepare(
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
                if ($deferred->predicate !== null) {
                    $active += SqlParameterNames::paths($deferred->predicate, $dialect);
                }
                foreach ([$deferred->insert, $deferred->assignments] as $clauses) {
                    foreach ($clauses as $clause) {
                        $active += SqlParameterNames::paths($clause, $dialect);
                    }
                }
            }
            $bindings = array_intersect_key($bindings, $active);
        }
        $mode = 'portable';
        $runtime = $statement->select?->hasRuntimeOptions();
        $checkPortable = $runtimeSyntax && !$fixed && ($deferred !== null || $runtime);
        if ($runtimeSyntax && $fixed) {
            $mode = $dialect->lexerMode();
        } elseif ($statement->select?->policyScopeParam !== null) {
            // Auto scopes use the client mode. Only dynamic key rewriting needs a mode
            // during generation. The fixed part is checked once in plan().
            $checkPortable = $nodes !== null || $textParams !== [];
            if ($specialize && $nodes !== null && $replacements !== []) {
                $mode = $dialect->lexerMode();
            }
        } elseif (($specialize || ($fixed && $dialect === SqlDialect::PgSql))
            && ($nodes !== null || $textParams !== [] || $deferred !== null || $runtime)
        ) {
            $mode = self::runtimeMode($dialect, $sql, $nodes, $deferred);
        }
        $fields = $nodes !== null ? FieldSetPlanner::plan($statement, $inputs, $nodes, $dialect) : null;
        $requireWhere = $nodes !== null && in_array($statement->kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)
            && self::hasWhere($nodes);
        return new SqlVariant(
            $sql, $bindings, $textParams, $nodes, $deferred, $mode, $fields, $checkPortable, $requireWhere,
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
     * @return 'portable'|'standard'|'mysql'|'sqlite'
     */
    private static function runtimeMode(
        SqlDialect $dialect,
        string $sql,
        ?array $nodes,
        ?SqlPolicyPlan $deferred,
    ): string {
        $mode = $dialect->lexerMode();
        $sensitive = match ($mode) {
            'standard' => static fn(string $part): bool =>
                SqlLexicalRules::mayHaveDollarQuote($part) || SqlLexer::nestedCommentOffset($part) !== null,
            'mysql' => static fn(string $part): bool =>
                SqlLexicalRules::mayHaveDollarQuote($part) || SqlLexicalRules::hasBackslashQuotes($part),
            'sqlite' => SqlLexicalRules::variesOnSqlite(...),
        };
        if ($sensitive($sql) || ($deferred?->predicate !== null && $sensitive($deferred->predicate))) {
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
