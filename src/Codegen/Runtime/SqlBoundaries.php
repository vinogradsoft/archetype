<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

/** @internal Byte offsets and boundaries of SQL code, excluding quoted text and comments. */
final class SqlBoundaries
{
    public const array DISJUNCTIONS = ['OR' => true, 'XOR' => true, '||' => true];
    private const array CLAUSES = [
        'WHERE' => 'where', 'HAVING' => 'having', 'LIMIT' => 'limit', 'RETURNING' => 'returning',
        'UNION' => 'setOperator', 'INTERSECT' => 'setOperator', 'EXCEPT' => 'setOperator',
    ];
    // A word at the start of an expression or name is not a trailing clause.
    private const array EXPECT_OPERAND = [
        'SELECT' => true, 'ALL' => true, 'DISTINCT' => true, 'AS' => true, 'FROM' => true, 'JOIN' => true,
        'UPDATE' => true, 'USING' => true, 'IN' => true, 'ESCAPE' => true, 'WHEN' => true,
        'INTO' => true, 'ON' => true, 'BY' => true, 'SET' => true, 'AND' => true, 'NOT' => true,
        'IS' => true, 'LIKE' => true, 'BETWEEN' => true, 'COLLATE' => true, 'THEN' => true,
        'ELSE' => true, 'CASE' => true, 'OVER' => true, ',' => true, '.' => true, ':' => true,
        '=' => true, '<' => true, '>' => true, '!' => true, '+' => true, '-' => true, '/' => true,
        '%' => true, '&' => true, '|' => true, '^' => true, '~' => true, '#' => true, '[' => true,
    ] + self::DISJUNCTIONS;
    private const array PHRASES = ['GROUP' => true, 'ORDER' => true, 'FETCH' => true, 'FOR' => true, 'LOCK' => true];

    public static function mayContainLineComment(string $sql): bool
    {
        return str_contains($sql, '--') || (str_contains($sql, '#') && preg_match('/#(?![{>-])/', $sql) === 1);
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
        return self::statementBody($head, $dialect) . (self::mayContainLineComment($head) ? "\n" : $separator);
    }

    /**
     * @return array{string, string, string} Leading trivia, expression, trailing trivia.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function fragmentEdges(string $sql, string $dialect = 'portable'): array
    {
        $sql = trim($sql);
        if (!str_contains($sql, '/*') && !str_contains($sql, '--')) {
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
        // Check the whole input before splitting it. The terminator may be in the tail.
        if ($operation !== null && str_contains($sql, ';')) {
            self::statementBody($sql, $dialect);
        }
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
        $window = $windowName = $windowAs = null;
        foreach (SqlLexer::scan($sql, SqlScan::Tokens, $dialect) as $offset => $word) {
            if ($word === SqlLexer::AMBIGUOUS && $operation !== null) {
                throw new \RuntimeException("Cannot locate {$operation} in ambiguous {$dialect} SQL at byte {$offset}");
            }
            $prev = $previous;
            $previous = $word;
            if ($prev === '.') {
                // A member is one identifier, even if it spells a keyword such as UNION.
                $previous = '"';
                $operand = false;
                continue;
            }
            // WINDOW can also be an alias. Never consume a following WHERE or UNION as its name.
            if ($word === 'WINDOW' || $window !== null || $windowName !== null || $windowAs !== null) {
                if ($word === '(' && $windowAs !== null) {
                    $positions['window'] ??= $windowAs;
                }
                $windowAs = $word === 'AS' ? $windowName : null;
                $windowName = $window;
                $window = !$operand && $word === 'WINDOW' ? $offset : null;
            }
            if ($pending !== null) {
                if ($pending === 'OFFSET') {
                    // SQLite also accepts OFFSET as an implicit column or table alias.
                    if (!in_array($word, ['FROM', 'WHERE', 'GROUP', 'ORDER', 'LIMIT', 'JOIN', ',', ';'], true)) {
                        $positions['offset'] ??= $start;
                    }
                } else {
                    $phrase = $pending . ' ' . $word;
                    if (in_array($phrase, ['FOR NO', 'FOR NO KEY', 'FOR KEY', 'LOCK IN', 'LOCK IN SHARE', 'ON DUPLICATE'], true)) {
                        $pending = $phrase;
                        continue;
                    }
                    $key = match ($phrase) {
                        'GROUP BY' => 'group',
                        'ORDER BY' => 'order',
                        'ON CONFLICT', 'ON DUPLICATE KEY' => 'conflict',
                        'FETCH FIRST', 'FETCH NEXT' => 'fetch',
                        'FOR UPDATE', 'FOR SHARE', 'FOR NO KEY UPDATE', 'FOR KEY SHARE', 'LOCK IN SHARE MODE' => 'lock',
                        default => null,
                    };
                    if ($key !== null) {
                        $positions[$key] ??= $start;
                        $pending = null;
                        $operand = true;
                        continue;
                    }
                }
                $pending = null;
            }
            $expectsOperand = $operand;
            $operand = isset(self::EXPECT_OPERAND[$word]) || ($word === '*' && !$operand);
            if ($statement === null && in_array($word, ['SELECT', 'UPDATE', 'DELETE', 'INSERT'], true)) {
                $statement = $word;
            } elseif (isset(self::CLAUSES[$word])) {
                $key = self::CLAUSES[$word];
                if (!$expectsOperand || $key === 'where' || $key === 'setOperator') {
                    $positions[$key] ??= $offset;
                    $operand = true;
                }
            } elseif ($word === 'SET' && ($statement === 'UPDATE' || $positions['conflict'] !== null)) {
                $positions['set'] ??= $offset;
            } elseif ($positions['set'] !== null && $word === 'FROM' && $prev !== 'DISTINCT') {
                $positions['from'] ??= $offset;
            } elseif ($word === 'OFFSET' && !$expectsOperand) {
                $pending = $word;
                $start = $offset;
                $operand = true;
            } elseif (isset(self::PHRASES[$word]) || ($word === 'ON' && $statement === 'INSERT')) {
                $pending = $word;
                $start = $offset;
            } elseif (isset(self::DISJUNCTIONS[$word]) && $positions['where'] !== null) {
                // The caller compares this position with the first clause after WHERE.
                $positions['whereDisjunction'] ??= $offset;
            } elseif ($word === ',' && $positions['limit'] !== null && $positions['returning'] === null && $positions['lock'] === null) {
                // MySQL and SQLite LIMIT offset, count specifies both bounds.
                $positions['offset'] ??= $offset;
            } elseif ($word === SqlLexer::PROJECTION) {
                $projection = true;
            } elseif ($word === SqlLexer::GROUP_BY && $projection) {
                $positions['group'] ??= $offset;
            }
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
