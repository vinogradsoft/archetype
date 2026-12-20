<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

use Archetype\Query\BindableQuery;

final class SqlParameters
{
    /**
     * PDO_PGSQL can resume parameter numbering at the first inner closing marker.
     * Hide only nested delimiters from the driver. Keep byte offsets and newlines.
     * @internal
     */
    public static function forPostgresPrepare(string $sql): string
    {
        if (!SqlLexicalRules::mayNest($sql)) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Fragments, 'standard') as $at => $span) {
            if ($span[0] !== '/' || strpos($span, '/*', 2) === false) {
                continue;
            }
            $out .= substr($sql, $start, $at - $start) . '/*'
                . strtr(substr($span, 2, -2), ['/*' => '  ', '*/' => '  ']) . '*/';
            $start = $at + strlen($span);
        }
        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /**
     * PDO accepts both spellings of a named slot, including when its value is null.
     * @internal
     * @param array<string, mixed> $bind
     */
    public static function availableParamName(string $base, array $bind): string
    {
        $name = $base;
        $suffix = 0;
        while (array_key_exists($name, $bind) || array_key_exists(':' . $name, $bind)) {
            $name = $base . '_' . ++$suffix;
        }
        return $name;
    }

    /**
     * Plan repeated names for PDO drivers that require a separate bind per occurrence.
     * The plan depends only on the final SQL, never on the values of the first execution.
     *
     * @internal
     * @return array{sql:string, bindings:array<string, list<string>>} Required names and their aliases, only for repeats.
     */
    public static function planNamedPlaceholders(string $sql): array
    {
        $names = [];
        $repeated = [];
        foreach (SqlLexer::scan($sql, SqlScan::Parameters, 'mysql') as $offset => $name) {
            if (isset($names[$name])) {
                $repeated[$offset] = $name;
            } else {
                $names[$name] = 1;
            }
        }
        if ($repeated === []) {
            return ['sql' => $sql, 'bindings' => []];
        }

        $out = '';
        $start = 0;
        $bindings = array_fill_keys(array_keys($names), []);
        foreach ($repeated as $offset => $name) {
            do {
                $alias = $name . '__dup' . ++$names[$name];
            } while (isset($names[$alias]));
            $bindings[$name][] = $alias;
            $out .= substr($sql, $start, $offset - $start) . ':' . $alias;
            $start = $offset + 1 + strlen($name);
        }

        return ['sql' => $out . substr($sql, $start), 'bindings' => $bindings];
    }

    /**
     * @param array<string, string> $map
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function replaceParamKeys(string $sql, array $map, string $dialect = 'portable'): string
    {
        if ($sql === '' || $map === []) {
            return $sql;
        }

        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Paths, $dialect) as $offset => $name) {
            $end = $offset + 1 + strlen($name);
            if (isset($map[$name])) {
                $out .= substr($sql, $start, $offset - $start) . ':' . $map[$name];
                $start = $end;
            }
        }

        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /**
     * Give a nested query its own set of placeholders. Rewrite all names in one
     * pass so generated names cannot be mistaken for another source key.
     * @internal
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
        return SqlBoundaries::beforeClause(self::replaceParamKeys($sql, $keys, $dialect), '', $dialect);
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
