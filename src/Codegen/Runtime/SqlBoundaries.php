<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

/** @internal Byte offsets and boundaries of SQL code, excluding quoted text and comments. */
final class SqlBoundaries
{
    public const array DISJUNCTIONS = ['OR' => true, 'XOR' => true, '||' => true];
    private const array CLAUSES = [
        'WHERE' => 'where', 'HAVING' => 'having', 'LIMIT' => 'limit', 'OFFSET' => 'offset', 'RETURNING' => 'returning',
        'UNION' => 'setOperator', 'INTERSECT' => 'setOperator', 'EXCEPT' => 'setOperator',
    ];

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
                && !str_starts_with($span, '/*!') && !str_starts_with($span, '/*M!'));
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
    public static function clausePositions(string $sql, string $dialect = 'portable'): array
    {
        $positions = [
            'set' => null, 'from' => null, 'where' => null, 'group' => null, 'having' => null,
            'window' => null, 'order' => null,
            'limit' => null, 'offset' => null, 'fetch' => null, 'lock' => null,
            'returning' => null, 'conflict' => null, 'setOperator' => null, 'whereDisjunction' => null,
        ];
        $pending = null;
        $start = 0;
        $update = false;
        $distinct = false;
        $projection = false;
        $window = $windowName = $windowAs = null;
        foreach (SqlLexer::scan($sql, SqlScan::Tokens, $dialect) as $offset => $word) {
            // Static tenant filters and dynamic policies can run before projection expansion.
            if ($word === SqlLexer::PROJECTION) {
                $projection = true;
            } elseif ($word === SqlLexer::GROUP_BY && $projection) {
                $positions['group'] ??= $offset;
            }
            // Only WINDOW name AS (...) starts a clause. SQLite also allows a column called window.
            if ($word === '(' && $windowAs !== null) {
                $positions['window'] ??= $windowAs;
            }
            $windowAs = $word === 'AS' ? $windowName : null;
            $windowName = $window;
            $window = $word === 'WINDOW' ? $offset : null;

            if ($pending !== null) {
                $phrase = $pending . ' ' . $word;
                if (in_array($phrase, ['FOR NO', 'FOR NO KEY', 'FOR KEY', 'LOCK IN', 'LOCK IN SHARE', 'ON DUPLICATE'], true)) {
                    $pending = $phrase;
                    continue;
                }
                $pending = null;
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
                    continue;
                }
            }
            if ($word === 'UPDATE') {
                $update = true;
            } elseif ($update && $word === 'SET') {
                $positions['set'] ??= $offset;
            } elseif ($positions['set'] !== null && $word === 'FROM' && !$distinct) {
                $positions['from'] ??= $offset;
            } elseif (in_array($word, ['ORDER', 'GROUP', 'FETCH', 'FOR', 'LOCK', 'ON'], true)) {
                $pending = $word;
                $start = $offset;
            } elseif (isset(self::CLAUSES[$word])) {
                $positions[self::CLAUSES[$word]] ??= $offset;
            } elseif (isset(self::DISJUNCTIONS[$word]) && $positions['where'] !== null) {
                // The caller compares this position with the first clause after WHERE.
                $positions['whereDisjunction'] ??= $offset;
            } elseif ($word === ',' && $positions['limit'] !== null && $positions['returning'] === null && $positions['lock'] === null) {
                // MySQL and SQLite LIMIT offset, count specifies both bounds.
                $positions['offset'] ??= $offset;
            }
            $distinct = $word === 'DISTINCT';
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
