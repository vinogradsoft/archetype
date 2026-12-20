<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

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
}
