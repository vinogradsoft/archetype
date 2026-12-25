<?php
declare(strict_types=1);

namespace Archetype\Sql;

/**
 * @internal One simple write. Names retain their original spelling and delimiters.
 * An unsupported target gives no facts. A known target can still have an unknown SET.
 */
final readonly class SqlDml
{
    /**
     * @param array<string, string|false>|null $columns Column to direct parameter path, or false for other values.
     * @param list<string> $where Predicate tokens, excluding the surrounding clauses.
     */
    private function __construct(
        public string $kind,
        public ?string $schema,
        public string $table,
        public ?string $alias,
        public ?array $columns,
        public array $where = [],
        public ?int $setOffset = null,
        public ?int $whereOffset = null,
    ) {}

    // A physical lookup can only address the simple names accepted by the read planner.
    public function simpleTable(bool $foldUnquoted = false): ?string
    {
        $parts = [];
        foreach ([$this->schema, $this->table] as $name) {
            if ($name === null) {
                continue;
            }
            if (SqlLexer::identifier(strtoupper($name)) === null) {
                return null;
            }
            $plain = SqlIdentifiers::unquoteName($name);
            $parts[] = $foldUnquoted && $plain === $name ? strtolower($plain) : $plain;
        }
        return implode('.', $parts);
    }

    /** @return array<string, string|false>|null */
    public function normalizedColumns(): ?array
    {
        if ($this->columns === null) {
            return null;
        }
        $columns = [];
        foreach ($this->columns as $raw => $path) {
            $name = SqlLexer::identifier(strtoupper($raw));
            if ($name === null) {
                return null;
            }
            $columns[$name] = isset($columns[$name]) ? false : $path;
        }
        return $columns;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function parse(string $sql, string $dialect = 'portable'): ?self
    {
        $tokens = $outer = $names = $offsets = $stack = [];
        $done = false;
        foreach (SqlLexer::scan($sql, SqlScan::Dml, $dialect) as $offset => $token) {
            if ($done || $token === SqlLexer::AMBIGUOUS
                || ($tokens === [] && !in_array($token, ['INSERT', 'UPDATE', 'DELETE', 'WITH'], true))) {
                return null;
            }
            if ($token === ';') {
                $done = true;
                continue;
            }
            $i = count($tokens);
            $tokens[] = $token;
            if (($token === ')' || $token === ']') && array_pop($stack) !== $token) {
                return null;
            }
            if ($stack === []) {
                $outer[$i] = $token;
                $offsets[$i] = $offset;
            }
            if ($token === '(' || $token === '[') {
                $stack[] = $token === '(' ? ')' : ']';
            } elseif (str_contains(SqlLexer::IDENTIFIER_START, $token[0]) || ord($token[0]) > 127
                || ($dialect === 'mysql' && $token[0] === '$')) {
                $names[$i] = substr($sql, $offset, strlen($token));
            } elseif (strlen($token) > 2 && str_contains('"`[', $token[0])) {
                $names[$i] = $token;
            }
        }
        if ($stack !== [] || $outer === []) {
            return null;
        }

        $target = self::target($outer, $names, $dialect);
        if ($target === null) {
            return null;
        }
        [$kind, $schema, $table, $alias, $i] = $target;
        if ($kind === 'INSERT') {
            return new self($kind, $schema, $table, $alias, self::insertColumns($tokens, $names, $i));
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect, outerTokens: $outer);
        $set = $positions['set'];
        $where = $positions['where'];
        $end = SqlBoundaries::endOfWhere($positions) ?? count($tokens);
        $boundary = $kind === 'UPDATE' ? ($set ?? count($tokens)) : ($where ?? $end);
        if ($i < $boundary && $alias === null && isset($names[$i]) && $tokens[$i] !== 'USING') {
            $alias = $names[$i++];
        }
        if ($kind === 'UPDATE') {
            if ($i !== $boundary) {
                return null;
            }
            // A dynamic SET may follow a complete literal target.
            if ($set === null) {
                return new self($kind, $schema, $table, $alias, null);
            }
            $cut = SqlBoundaries::endOfSet($positions) ?? count($tokens);
            // Even when a is the alias, SET a.b can write a PostgreSQL composite column a.
            $qualifier = $dialect === 'mysql' ? SqlIdentifiers::unquoteName($alias ?? $table) : null;
            $columns = self::assignments($outer, $names, $set + 1, $cut, $qualifier);
        } else {
            if ($i !== $boundary && ($tokens[$i] ?? '') !== 'USING') {
                return null;
            }
            $columns = [];
        }
        $predicate = $where === null || $where >= $end ? [] : array_slice($tokens, $where + 1, $end - $where - 1);
        return new self(
            $kind, $schema, $table, $alias, $columns, $predicate,
            $set === null ? null : $offsets[$set], $where === null ? null : $offsets[$where],
        );
    }

    /**
     * @param array<int, string> $outer
     * @param array<int, string> $names
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @return array{string, ?string, string, ?string, int}|null Kind, schema, table, explicit alias and next token.
     */
    private static function target(array $outer, array $names, string $dialect): ?array
    {
        $i = 0;
        if ($outer[0] === 'WITH') {
            $i = array_find_key($outer, static fn(string $token): bool =>
                in_array($token, ['INSERT', 'UPDATE', 'DELETE', 'SELECT'], true)) ?? 0;
        }
        $kind = $outer[$i++];
        if ($kind === 'DELETE' || $kind === 'INSERT') {
            if (($outer[$i] ?? '') !== ($kind === 'DELETE' ? 'FROM' : 'INTO')) {
                return null;
            }
            ++$i;
        } elseif ($kind !== 'UPDATE') {
            return null;
        }
        // UPDATE IGNORE t can also update a table named ignore with alias t.
        $only = $kind !== 'INSERT' && ($outer[$i] ?? '') === 'ONLY';
        $modifiers = $kind === 'UPDATE' ? SqlKeywords::MYSQL_UPDATE_MODIFIERS : [];
        if ($dialect === 'portable' && ($only || isset($modifiers[$outer[$i] ?? '']))) {
            return null;
        }
        if ($dialect === 'standard' && $only) {
            ++$i;
        } elseif ($dialect === 'mysql') {
            foreach ($modifiers as $modifier => $_) {
                if (($outer[$i] ?? '') === $modifier) {
                    ++$i;
                }
            }
        }
        $schema = $alias = null;
        if (($outer[$i + 1] ?? '') === '.') {
            if (!isset($names[$i])) {
                return null;
            }
            $schema = $names[$i];
            $i += 2;
        }
        if (!isset($names[$i])) {
            return null;
        }
        $table = $names[$i++];
        if (($outer[$i] ?? '') === 'AS') {
            $alias = $names[++$i] ?? null;
            if ($alias === null) {
                return null;
            }
            ++$i;
        }
        return [$kind, $schema, $table, $alias, $i];
    }

    /**
     * @param list<string> $tokens
     * @param array<int, string> $names
     * @return array<string, string|false>|null
     */
    private static function insertColumns(array $tokens, array $names, int $i): ?array
    {
        $columns = [];
        if (($tokens[$i] ?? '') === '(') {
            do {
                if (!isset($names[++$i])) {
                    return null;
                }
                $columns[$names[$i++]] = false;
            } while (($tokens[$i] ?? '') === ',');
            if (($tokens[$i++] ?? '') !== ')') {
                return null;
            }
        }
        if (!in_array($tokens[$i] ?? '', ['VALUES', 'VALUE', 'DEFAULT', 'SELECT', 'WITH'], true)) {
            return null;
        }
        // Only one complete tuple of direct parameters can identify the inserted row.
        if ($tokens[$i++] !== 'VALUES' || ($tokens[$i++] ?? '') !== '(') {
            return $columns;
        }
        $bindings = [];
        foreach ($columns as $column => $_) {
            if ($bindings !== [] && ($tokens[$i++] ?? '') !== ',') {
                return $columns;
            }
            $value = $tokens[$i++] ?? '';
            if (!str_starts_with($value, ':') || $value === ':') {
                return $columns;
            }
            $bindings[$column] = substr($value, 1);
        }
        return ($tokens[$i++] ?? '') === ')' && in_array($tokens[$i] ?? '', ['', 'ON', 'RETURNING'], true)
            ? $bindings : $columns;
    }

    /**
     * Only outer commas terminate an assignment. The entire value must be one parameter to prove a binding.
     * @param array<int, string> $outer
     * @param array<int, string> $names
     * @return array<string, string|false>|null
     */
    private static function assignments(array $outer, array $names, int $i, int $end, ?string $qualifier): ?array
    {
        $columns = [];
        do {
            if (isset($names[$i]) && ($outer[$i + 1] ?? '') === '.') {
                if ($qualifier === null || strcasecmp(SqlIdentifiers::unquoteName($names[$i]), $qualifier) !== 0) {
                    return null;
                }
                $i += 2;
            }
            if (!isset($names[$i]) || ($outer[$i + 1] ?? '') !== '=' || $i + 2 >= $end || $outer[$i + 2] === ',') {
                return null;
            }
            $column = $names[$i];
            $value = $outer[$i + 2];
            $i += 3;
            $columns[$column] = !isset($columns[$column]) && str_starts_with($value, ':') && $value !== ':'
                && ($i === $end || ($outer[$i] ?? '') === ',') ? substr($value, 1) : false;
            while ($i < $end && ($outer[$i] ?? '') !== ',') {
                ++$i;
            }
        } while ($i++ < $end);
        return $columns;
    }
}
