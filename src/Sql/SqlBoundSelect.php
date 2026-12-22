<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @internal A projection and complete equality predicate on one table. No expressions or joins. */
final readonly class SqlBoundSelect
{
    /**
     * @param array<string, string>|null $columns Output name to physical column, null for a single star.
     * @param array<string, string> $predicates Physical column to bound parameter.
     */
    private function __construct(
        public string $table,
        public ?array $columns,
        public array $predicates,
    ) {}

    public static function parse(string $sql): ?self
    {
        $tokens = [];
        $from = null;
        foreach (SqlLexer::scan($sql, SqlScan::Dml) as $offset => $token) {
            if ($token === SqlLexer::AMBIGUOUS) {
                return null;
            }
            if ($token === 'FROM') {
                $from = count($tokens);
            }
            // PDO rows and table names can be case sensitive.
            $tokens[] = substr($sql, $offset, strlen($token));
        }
        if (strtoupper($tokens[0] ?? '') !== 'SELECT' || $from === null || $from < 2) {
            return null;
        }
        if (end($tokens) === ';') {
            array_pop($tokens);
        }
        $i = $from + 1;
        $table = $qualifier = $tokens[$i++] ?? '';
        if (!self::isName($table)) {
            return null;
        }
        if (($tokens[$i] ?? '') === '.') {
            ++$i;
            $qualifier = $tokens[$i++] ?? '';
            if (!self::isName($qualifier)) {
                return null;
            }
            $table .= '.' . $qualifier;
        }
        if (strtoupper($tokens[$i] ?? '') !== 'WHERE') {
            if (strtoupper($tokens[$i] ?? '') === 'AS') {
                ++$i;
            }
            $qualifier = $tokens[$i++] ?? '';
            if (!self::isName($qualifier) || strtoupper($tokens[$i] ?? '') !== 'WHERE') {
                return null;
            }
        }

        $predicates = SqlClauses::boundEqualities(array_slice($tokens, $i + 1), 'AND', $qualifier);
        if ($predicates === null) {
            return null;
        }

        $columns = $seen = [];
        $i = 1;
        do {
            $column = $tokens[$i++];
            $qualified = $column === $qualifier && ($tokens[$i] ?? '') === '.';
            if ($qualified) {
                ++$i;
                $column = $tokens[$i++] ?? '';
            }
            if ($column === '*' && $columns === [] && $i === $from) {
                return new self($table, null, $predicates);
            }
            $output = $column;
            if (strtoupper($tokens[$i] ?? '') === 'AS') {
                ++$i;
                $output = $tokens[$i++] ?? '';
            }
            if (!SqlClauses::isColumn($column, $qualified) || !self::isName($output) || isset($seen[strtoupper($output)])) {
                return null;
            }
            $columns[$output] = $column;
            $seen[strtoupper($output)] = true;
            if ($i === $from) {
                return new self($table, $columns, $predicates);
            }
        } while (($tokens[$i++] ?? '') === ',' && $i < $from);
        return null;
    }

    private static function isName(string $token): bool
    {
        $word = strtoupper($token);
        return SqlLexer::identifier($word) === $word;
    }
}
