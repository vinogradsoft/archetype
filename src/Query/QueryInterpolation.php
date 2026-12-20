<?php
declare(strict_types=1);

namespace Archetype\Query;

use Archetype\Codegen\Runtime\SqlBoundaries;
use Archetype\Codegen\Runtime\SqlFragments;
use Archetype\Codegen\Runtime\SqlIdentifiers;
use Archetype\Codegen\Runtime\SqlParameters;

/** @internal Embeds query objects and their bindings for the query builder and generated SQL. */
final class QueryInterpolation
{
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
        $sql = (string)$query;
        $keys = [];
        foreach ($query->getBindParams() as $key => $value) {
            $name = ltrim($key, ':');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
                throw new \InvalidArgumentException("Invalid subquery parameter '{$key}'");
            }
            $target = $prefix . $name;
            if (array_key_exists($target, $bind)) {
                throw new \RuntimeException("Subquery parameter '{$target}' is already bound");
            }
            $keys[$name] = $target;
            $bind[$target] = $value;
        }
        return SqlBoundaries::beforeClause(SqlParameters::replaceParamKeys($sql, $keys, $dialect), '', $dialect);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $bind
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function replaceTextParams(
        string $sql,
        array $params,
        string $mode,
        ?array &$bind = null,
        string $site = '0',
        string $dialect = 'portable',
    ): string {
        if ($params === []) {
            return $sql;
        }

        $replacements = [];
        $nested = [];
        $index = 0;
        foreach ($params as $name => $value) {
            $replacements['${' . $name . '}'] = self::formatTextParam($value, $mode, $site, $index, $nested, $dialect);
        }
        $sql = SqlFragments::mapSqlCode($sql, static fn(string $part): string => strtr($part, $replacements), $dialect);
        if ($nested !== []) {
            if ($bind === null) {
                throw new \InvalidArgumentException('A bind array is required for a parameterized subquery');
            }
            if (array_intersect_key($bind, $nested) !== []) {
                throw new \RuntimeException('Subquery binding collides with an existing parameter');
            }
            $bind += $nested;
        }
        return $sql;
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

        if ($mode === 'identifier') {
            return SqlIdentifiers::identifier($value);
        } elseif ($mode !== 'raw') {
            throw new \RuntimeException("Unsupported text substitution mode: {$mode}");
        }
        return $value;
    }
}
