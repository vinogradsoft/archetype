<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @internal Byte offsets and boundaries of SQL code, excluding quoted text and comments. */
final class SqlBoundaries
{
    public const array DISJUNCTIONS = ['OR' => true, 'XOR' => true, '||' => true];
    private const array STATEMENTS = ['SELECT' => true, 'UPDATE' => true, 'INSERT' => true, 'DELETE' => true];
    private const array CLAUSES = [
        'WHERE' => 'where', 'LIMIT' => 'limit', 'HAVING' => 'having', 'RETURNING' => 'returning',
        'UNION' => 'setOperator', 'INTERSECT' => 'setOperator', 'EXCEPT' => 'setOperator',
    ];
    private const array PHRASES = [
        'GROUP' => true, 'ORDER' => true, 'FOR' => true, 'LOCK' => true, 'FETCH' => true,
        'FOR NO' => true, 'FOR NO KEY' => true, 'FOR KEY' => true, 'LOCK IN' => true,
        'LOCK IN SHARE' => true, 'ON DUPLICATE' => true,
        'GROUP BY' => 'group', 'ORDER BY' => 'order', 'ON CONFLICT' => 'conflict', 'ON DUPLICATE KEY' => 'conflict',
        'FETCH FIRST' => 'fetch', 'FETCH NEXT' => 'fetch', 'FOR UPDATE' => 'lock', 'FOR SHARE' => 'lock',
        'FOR NO KEY UPDATE' => 'lock', 'FOR KEY SHARE' => 'lock', 'LOCK IN SHARE MODE' => 'lock',
    ];

    // A word at the start of an expression or name is not a trailing clause.
    private const array EXPECT_OPERAND = [
        'FROM' => true, 'SET' => true, 'ON' => true, ',' => true, 'DISTINCT' => true, 'AS' => true, 'JOIN' => true,
        'USING' => true, 'IN' => true, 'ESCAPE' => true, 'WHEN' => true,
        'INTO' => true, 'BY' => true, 'AND' => true, 'NOT' => true,
        'IS' => true, 'LIKE' => true, 'BETWEEN' => true, 'COLLATE' => true, 'THEN' => true,
        'ELSE' => true, 'CASE' => true, 'OVER' => true, '.' => true, ':' => true,
        '=' => true, '<' => true, '>' => true, '!' => true, '+' => true, '-' => true, '/' => true,
        '%' => true, '&' => true, '|' => true, '^' => true, '~' => true, '#' => true, '[' => true,
    ] + self::DISJUNCTIONS + self::STATEMENTS;
    private const array STRUCTURAL = self::CLAUSES + self::STATEMENTS + self::PHRASES + self::DISJUNCTIONS + [
        'SET' => true, 'FROM' => true, 'ON' => true, 'OFFSET' => true, 'WINDOW' => true, ',' => true,
        SqlLexer::PROJECTION => true, SqlLexer::GROUP_BY => true, SqlLexer::AMBIGUOUS => true, ';' => true,
    ];

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function mayContainLineComment(string $sql, string $dialect = 'portable'): bool
    {
        if (str_contains($sql, '--')) {
            return true;
        }
        if (!str_contains($sql, '#')) {
            return false;
        }
        if ($dialect !== 'mysql') {
            return preg_match('/#(?![{>-])/', $sql) === 1;
        }
        foreach (SqlLexer::scan($sql, SqlScan::Statement, $dialect) as $span) {
            if ($span[0] === '#') {
                return true;
            }
        }
        return false;
    }

    /** Only needed for SQL supplied by the caller when the client gives us no syntax. */
    public static function assertPortable(string $sql, string $statement): void
    {
        if (!SqlLexicalRules::hasVariableSpans($sql) && !SqlLexicalRules::mayNest($sql)
            && !str_contains($sql, '--') && !str_contains($sql, '#')) {
            return;
        }
        $others = [
            SqlLexer::scan($sql, SqlScan::Statement, 'mysql'),
            SqlLexer::scan($sql, SqlScan::Statement, 'sqlite'),
        ];
        $message = "Cannot compose raw SQL for '{$statement}' without a known dialect";
        foreach (SqlLexer::scan($sql, SqlScan::Statement, 'standard') as $offset => $span) {
            foreach ($others as $other) {
                if ($span === SqlLexer::AMBIGUOUS || $other->key() !== $offset || $other->current() !== $span) {
                    throw new \RuntimeException($message);
                }
                $other->next();
            }
        }
        foreach ($others as $other) {
            if ($other->valid()) {
                throw new \RuntimeException($message);
            }
        }
    }

    /**
     * Expose SQL boundaries without interpreting punctuation inside quotes or comments.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function codeMask(string $sql, string $dialect = 'portable'): string
    {
        $code = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Spans, $dialect) as $offset => $span) {
            // Preserve byte offsets. MySQL and MariaDB can execute versioned comments.
            $comment = $span[0] === '#' || $span[0] === '-' || ($span[0] === '/' && $span !== SqlLexer::PROJECTION && $span !== SqlLexer::GROUP_BY
                && !SqlLexer::isExecutableComment($span));
            $code .= substr($sql, $start, $offset - $start) . str_repeat($comment ? ' ' : 'x', strlen($span));
            $start = $offset + strlen($span);
        }
        return $code . substr($sql, $start);
    }

    /**
     * Keep trailing comments in the same statement as the clause being added.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function statementBody(string $sql, string $dialect = 'portable'): string
    {
        if (!str_contains($sql, ';')) {
            return rtrim($sql);
        }
        $code = self::codeMask($sql, $dialect);
        $end = strpos($code, ';');
        if ($end !== false && trim(substr($code, $end), " \t\n\r\v\f;") !== '') {
            throw new \RuntimeException('SQL clause composition requires a single statement');
        }
        while ($end !== false) {
            $sql[$end] = ' ';
            $end = strpos($code, ';', $end + 1);
        }
        return rtrim($sql);
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function beforeClause(string $head, string $separator = ' ', string $dialect = 'portable'): string
    {
        return self::statementBody($head, $dialect) . (self::mayContainLineComment($head, $dialect) ? "\n" : $separator);
    }

    /**
     * @return array{string, string, string} Leading trivia, expression, trailing trivia.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function fragmentEdges(string $sql, string $dialect = 'portable'): array
    {
        $sql = trim($sql);
        if (!str_contains($sql, '/*') && !str_contains($sql, '--') && ($dialect !== 'mysql' || !str_contains($sql, '#'))) {
            return ['', $sql, ''];
        }
        $code = self::codeMask($sql, $dialect);
        $end = strlen(rtrim($code));
        if ($end === 0) {
            return ['', '', ''];
        }
        $start = strlen($code) - strlen(ltrim($code));
        return [substr($sql, 0, $start), substr($sql, $start, $end - $start), substr($sql, $end)];
    }

    /**
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     * @return array{set:?int,from:?int,where:?int,group:?int,having:?int,window:?int,order:?int,limit:?int,offset:?int,
     *     fetch:?int,lock:?int,returning:?int,conflict:?int,setOperator:?int,whereDisjunction:?int}
     */
    public static function clausePositions(string $sql, string $dialect = 'portable', ?string $operation = null): array
    {
        $positions = [
            'set' => null, 'from' => null, 'where' => null, 'group' => null, 'having' => null,
            'window' => null, 'order' => null,
            'limit' => null, 'offset' => null, 'fetch' => null, 'lock' => null,
            'returning' => null, 'conflict' => null, 'setOperator' => null, 'whereDisjunction' => null,
        ];
        $pending = null;
        $start = 0;
        $statement = null;
        $operand = true;
        $previous = null;
        $projection = false;
        foreach (SqlLexer::scan($sql, SqlScan::Tokens, $dialect) as $offset => $word) {
            $prev = $previous;
            $previous = $word;
            $expectsOperand = $operand;
            $operand = isset(self::EXPECT_OPERAND[$word]) || ($word === '*' && !$operand)
                || ($word === 'ALL' && $prev !== 'LIMIT');
            if ($pending === null && $prev !== '.' && !isset(self::STRUCTURAL[$word])) {
                continue;
            }
            if ($word === SqlLexer::AMBIGUOUS && $operation !== null) {
                throw new \RuntimeException("Cannot locate {$operation} in ambiguous {$dialect} SQL at byte {$offset}");
            }
            if ($word === ';' && $operation !== null) {
                // A second statement may follow the clause where the caller will split the SQL.
                self::statementBody($sql, $dialect);
                break;
            }
            if ($prev === '.') {
                // A qualified member cannot start a clause or an operator.
                $previous = '"';
                $operand = false;
                continue;
            }
            if ($pending !== null) {
                if ($pending === 'OFFSET') {
                    // SQLite also accepts OFFSET as an implicit column or table alias.
                    if (!in_array($word, ['FROM', 'WHERE', 'GROUP', 'ORDER', 'LIMIT', 'JOIN', ',', ';'], true)) {
                        $positions['offset'] ??= $start;
                    }
                } elseif ($pending === 'WINDOW') {
                    // WINDOW may itself be an alias. Do not consume a following WHERE or UNION.
                    if (!isset(self::CLAUSES[$word]) && !isset(self::PHRASES[$word])) {
                        $pending = 'WINDOW name';
                        $operand = false;
                        continue;
                    }
                } elseif ($pending === 'WINDOW name' && $word === 'AS') {
                    $pending = 'WINDOW name AS';
                    $operand = true;
                    continue;
                } elseif ($pending === 'WINDOW name AS' && $word === '(') {
                    $positions['window'] ??= $start;
                } else {
                    $phrase = $pending . ' ' . $word;
                    $key = self::PHRASES[$phrase] ?? null;
                    if ($key === true) {
                        $pending = $phrase;
                        continue;
                    }
                    if ($key !== null) {
                        $positions[$key] ??= $start;
                        $pending = null;
                        $operand = true;
                        continue;
                    }
                }
                $pending = null;
            }

            if (isset(self::CLAUSES[$word])) {
                $key = self::CLAUSES[$word];
                if (!$expectsOperand || $key === 'where' || $key === 'setOperator') {
                    if ($operation === 'ON CONFLICT' && $key === 'returning' && $positions['returning'] !== null) {
                        throw new \RuntimeException('SQL already contains RETURNING');
                    }
                    $positions[$key] ??= $offset;
                    $operand = true;
                }
            } elseif ($statement === null && isset(self::STATEMENTS[$word])) {
                $statement = $word;
            } elseif (isset(self::PHRASES[$word]) || ($word === 'ON' && $statement === 'INSERT')
                || (!$expectsOperand && ($word === 'OFFSET' || $word === 'WINDOW'))) {
                $pending = $word;
                $start = $offset;
                $operand = $word === 'ON' || $word === 'OFFSET';
            } elseif ($positions['where'] !== null && isset(self::DISJUNCTIONS[$word])) {
                $positions['whereDisjunction'] ??= $offset;
            } elseif ($word === 'SET' && ($statement === 'UPDATE' || $positions['conflict'] !== null)) {
                $positions['set'] ??= $offset;
            } elseif ($word === 'FROM' && $positions['set'] !== null && $prev !== 'DISTINCT') {
                $positions['from'] ??= $offset;
            } elseif ($word === ',' && $positions['limit'] !== null && $positions['returning'] === null && $positions['lock'] === null) {
                // MySQL and SQLite LIMIT offset, count specifies both bounds.
                $positions['offset'] ??= $offset;
            } elseif ($word === SqlLexer::PROJECTION) {
                $projection = true;
            } elseif ($word === SqlLexer::GROUP_BY && $projection) {
                $positions['group'] ??= $offset;
            }
        }
        if ($operation === 'ON CONFLICT' && $previous === null) {
            throw new \RuntimeException('Empty SQL');
        }
        if ($operation === 'WHERE' && $positions['setOperator'] === null && ($statement === null || $statement === 'INSERT')) {
            throw new \RuntimeException("Cannot locate WHERE without an outer SELECT, UPDATE or DELETE in {$dialect} SQL");
        }
        return $positions;
    }

    /**
     * @param array<int, ?int> $positions
     */
    public static function firstTopLevelPos(array $positions): ?int
    {
        $cut = null;
        foreach ($positions as $pos) {
            if ($pos === null) {
                continue;
            }
            if ($cut === null || $pos < $cut) {
                $cut = $pos;
            }
        }
        return $cut;
    }
}
