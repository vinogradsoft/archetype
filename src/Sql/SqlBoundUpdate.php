<?php
declare(strict_types=1);

namespace Archetype\Sql;

/**
 * @internal Complete single-table UPDATE with bound assignments and equality predicates.
 * The caller still needs to verify the identity columns and parameter sources.
 */
final readonly class SqlBoundUpdate
{
    /**
     * @param array<string, string> $assignments Column to bound parameter.
     * @param array<string, string> $predicates Column to bound parameter.
     */
    private function __construct(
        public string $table,
        public array $assignments,
        public array $predicates,
    ) {}

    public static function parse(string $sql): ?self
    {
        $tokens = self::tokens($sql);
        if (($tokens[0] ?? '') !== 'UPDATE' || ($tokens[2] ?? '') !== 'SET') {
            return null;
        }
        $where = array_search('WHERE', $tokens, true);
        if ($where === false) {
            return null;
        }
        $set = SqlClauses::boundEqualities(array_slice($tokens, 3, $where - 3), ',');
        $key = SqlClauses::boundEqualities(array_slice($tokens, $where + 1), 'AND');
        return $set !== null && $key !== null ? new self($tokens[1], $set, $key) : null;
    }

    /** The read must expose the actual columns of the same table, without aliases or expressions. */
    public function matchesRead(string $sql): bool
    {
        $tokens = self::tokens($sql);
        $from = array_search('FROM', $tokens, true);
        if (($tokens[0] ?? '') !== 'SELECT' || $from === false || $from % 2 !== 0
            || ($tokens[$from + 1] ?? '') !== $this->table
            || !in_array($tokens[$from + 2] ?? '', ['', 'WHERE', 'ORDER', 'LIMIT'], true)
            || array_intersect(array_slice($tokens, $from + 2), ['SELECT', 'FROM', 'JOIN', 'UNION', 'EXCEPT', 'INTERSECT', ';']) !== []) {
            return false;
        }
        if ($from === 2 && $tokens[1] === '*') {
            return true;
        }
        $columns = [];
        for ($i = 1; $i < $from; $i += 2) {
            if (!SqlClauses::isColumn($tokens[$i]) || ($i + 1 < $from && $tokens[$i + 1] !== ',')) {
                return false;
            }
            $columns[$tokens[$i]] = true;
        }
        return array_diff_key($this->assignments + $this->predicates, $columns) === [];
    }

    /** @return list<string> */
    private static function tokens(string $sql): array
    {
        $tokens = [];
        $table = false;
        foreach (SqlLexer::scan($sql, SqlScan::Dml) as $offset => $token) {
            if ($token === SqlLexer::AMBIGUOUS) {
                return [];
            }
            // MySQL may distinguish table names by case. Keep the original spelling.
            if ($table && SqlLexer::identifier($token) !== $token) {
                return [];
            }
            $tokens[] = $table ? substr($sql, $offset, strlen($token)) : $token;
            $table = $token === 'UPDATE' || $token === 'FROM';
        }
        if (end($tokens) === ';') {
            array_pop($tokens);
        }
        return $tokens;
    }
}
