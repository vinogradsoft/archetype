<?php
declare(strict_types=1);

namespace Archetype\Query;

use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlIdentifiers;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;

/** @internal Embeds query objects and their bindings for the query builder and generated SQL. */
final class QueryInterpolation
{
    public static function assertDialect(BindableQuery $query, string $dialect): void
    {
        $source = $query->dialect;
        if ($dialect !== 'portable' && $source !== null && $source->lexerMode() !== $dialect) {
            throw new \RuntimeException("Query dialect {$source->value} is incompatible with {$dialect} SQL");
        }
    }

    /**
     * Give a nested query its own set of placeholders. Rewrite all names in one
     * pass so generated names cannot be mistaken for another source key.
     * @param array<string, mixed> $bind
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function embedQuery(
        BindableQuery $query,
        string $prefix,
        array &$bind,
        string $dialect = 'portable',
    ): string {
        self::assertDialect($query, $dialect);
        $sql = (string)$query;
        $keys = [];
        $pending = [];
        foreach ($query->getBindParams() as $key => $value) {
            $name = SqlParameters::bindingName($key)
                ?? throw new \InvalidArgumentException("Invalid subquery parameter '{$key}', expected name or :name");
            $target = $prefix . $name;
            if (isset($keys[$name]) || SqlParameters::hasBinding($target, $bind)) {
                throw new \RuntimeException("Subquery parameter '{$target}' collides with an existing binding");
            }
            $keys[$name] = $target;
            $pending[$target] = $value;
        }
        $sql = SqlParameters::replaceParamKeys($sql, $keys, $dialect, requireBindings: true);
        $sql = SqlBoundaries::beforeClause($sql, '', $dialect);
        $bind += $pending;
        return $sql;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $bind
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @return array<string, string> Formatted once per distinct name, in input order.
     */
    public static function formatTextParams(
        array $params,
        string $mode,
        ?array &$bind = null,
        string $site = '0',
        string $dialect = 'portable',
    ): array {
        $values = [];
        // Keep all changes local until every nested query has been validated.
        $bindings = $bind ?? [];
        $index = 0;
        foreach ($params as $name => $value) {
            $values[$name] = self::formatTextParam($value, $mode, $site, $index, $bindings, $dialect);
        }
        if ($bind !== null) {
            $bind = $bindings;
        } elseif ($bindings !== []) {
            throw new \InvalidArgumentException('A bind array is required for a parameterized subquery');
        }
        return $values;
    }

    /**
     * @param array<string, mixed> $bindings
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    private static function formatTextParam(
        mixed $value,
        string $mode,
        string $site,
        int &$index,
        array &$bindings,
        string $dialect,
    ): string {
        if ($mode === 'none') {
            throw new \RuntimeException('Text substitution is disabled');
        }
        if ($mode === 'identifier') {
            return SqlIdentifiers::textList($value);
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::formatTextParam($item, $mode, $site, $index, $bindings, $dialect);
            }
            return implode(', ', $parts);
        }
        if ($value instanceof BindableQuery && $mode === 'raw') {
            return self::embedQuery($value, "__text_{$site}_" . $index++ . '_', $bindings, $dialect);
        }
        if (is_object($value)) {
            if (!method_exists($value, '__toString')) {
                throw new \RuntimeException('Text param must be scalar or stringable');
            }
            $value = (string)$value;
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        } elseif ($value === null) {
            throw new \RuntimeException('Text param cannot be null');
        } else {
            $value = (string)$value;
        }

        if ($mode !== 'raw') {
            throw new \RuntimeException("Unsupported text substitution mode: {$mode}");
        }
        if ((str_contains($value, ':') || str_contains($value, '?')
            || (($dialect === 'sqlite' || $dialect === 'portable') && SqlLexicalRules::mayHaveSqliteParameters($value)))
            && SqlLexer::scan($value, SqlScan::RawParameters, $dialect)->valid()) {
            throw new \RuntimeException('Use BindableQuery for a text substitution with SQL parameters');
        }
        return $value;
    }
}
