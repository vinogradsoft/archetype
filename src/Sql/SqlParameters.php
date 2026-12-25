<?php
declare(strict_types=1);

namespace Archetype\Sql;

final class SqlParameters
{
    private const string BINDING_KEY = '/\G:?[' . SqlLexer::IDENTIFIER_START . '][' . SqlLexer::IDENTIFIER_CHARS . ']*\z/';

    /**
     * A public array key may spell the name with one leading colon. SQL tokens
     * and mapper paths have their own grammar and must not be normalized here.
     * @internal
     */
    public static function bindingName(int|string $key): ?string
    {
        if (!is_string($key) || preg_match(self::BINDING_KEY, $key) !== 1) {
            return null;
        }
        return $key[0] === ':' ? substr($key, 1) : $key;
    }

    /**
     * Match PDO_PGSQL's placeholder scan to PostgreSQL's string and comment
     * boundaries for both query() and prepare(). Keep byte offsets intact.
     * @internal
     */
    public static function forPostgresPrepare(string $sql): string
    {
        $hasCr = str_contains($sql, "\r");
        $mayContinue = str_contains($sql, "\\'") && ($hasCr || str_contains($sql, "\n"));
        $mayEndComment = $hasCr && str_contains($sql, '--');
        if (!$mayContinue && !$mayEndComment && !SqlLexicalRules::mayNest($sql)) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::PostgresPrepare, 'standard') as $at => $span) {
            $out .= substr($sql, $start, $at - $start) . match ($span[0]) {
                "\r" => "\n",
                // Consume pairs so only an odd final backslash escapes a quote.
                "'" => strtr($span, ["\\\\" => "\\\\", "\\'" => "''"]),
                default => '/*' . strtr(substr($span, 2, -2), ['/*' => '  ', '*/' => '  ']) . '*/',
            };
            $start = $at + strlen($span);
        }
        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /**
     * PDO accepts both spellings of a named slot, including when its value is null.
     * @internal
     * @param array<string, mixed> $bind
     */
    public static function hasBinding(string $name, array $bind): bool
    {
        return array_key_exists($name, $bind) || array_key_exists(':' . $name, $bind);
    }

    /**
     * @internal
     * @param array<string, mixed> $bind
     */
    public static function availableParamName(string $base, array $bind): string
    {
        $name = $base;
        $suffix = 0;
        while (self::hasBinding($name, $bind)) {
            $name = $base . '_' . ++$suffix;
        }
        return $name;
    }

    /**
     * @internal Inspect a complete query or builder argument before composing it with other SQL.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @return iterable<int, string>
     */
    public static function queryParameters(string $sql, string $dialect): iterable
    {
        // A plain expression ending in its only marker needs no lexical analysis.
        $first = strcspn($sql, SqlScan::DRIVER_START);
        if (!isset($sql[$first])) {
            return [];
        }
        if ($sql[$first] === '?' && !isset($sql[$first + 1])) {
            return [$first => ''];
        }
        if ($sql[$first] === ':' && preg_match(self::BINDING_KEY, $sql, offset: $first) === 1) {
            return [$first => substr($sql, $first + 1)];
        }
        if ($dialect === 'portable') {
            SqlBoundaries::assertPortable($sql, 'Query');
        }
        return SqlLexer::scan($sql, SqlScan::RawParameters, $dialect);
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
    public static function replaceParamKeys(
        string $sql,
        array $map,
        string $dialect = 'portable',
        bool $requireBindings = false,
    ): string {
        if ($sql === '' || ($map === [] && !$requireBindings)) {
            return $sql;
        }

        if (!$requireBindings) {
            SqlBoundaries::checkDollarSyntax($sql, $dialect, 'parameters');
        }

        // Compiler passes can rename a subset of the paths. Embedded SQL must
        // supply every binding itself, even if the outer query uses the same name.
        $parameters = $requireBindings
            ? self::queryParameters($sql, $dialect)
            : SqlLexer::scan($sql, SqlScan::Paths, $dialect);
        $out = '';
        $start = 0;
        foreach ($parameters as $offset => $name) {
            $end = $offset + 1 + strlen($name);
            if ($requireBindings && ($sql[$offset] !== ':' || !isset($map[$name]))) {
                throw new \RuntimeException('Use :name and a matching binding for each subquery parameter');
            }
            if (isset($map[$name])) {
                $out .= substr($sql, $start, $offset - $start) . ':' . $map[$name];
                $start = $end;
            }
        }

        return $start === 0 ? $sql : $out . substr($sql, $start);
    }
}
