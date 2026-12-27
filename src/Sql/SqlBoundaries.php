<?php
declare(strict_types=1);

namespace Archetype\Sql;

/**
 * @internal Boundaries of SQL code, excluding quoted text and comments.
 * @phpstan-type Positions array{set:?int,from:?int,where:?int,group:?int,having:?int,window:?int,order:?int,limit:?int,offset:?int,
 *     fetch:?int,lock:?int,returning:?int,conflict:?int,setOperator:?int,whereDisjunction:?int}
 */
final class SqlBoundaries
{
    private const array PHRASES = [
        'FOR NO' => true, 'FOR NO KEY' => true, 'FOR KEY' => true, 'LOCK IN' => true,
        'LOCK IN SHARE' => true, 'ON DUPLICATE' => true,
        'GROUP BY' => 'group', 'ORDER BY' => 'order', 'ON CONFLICT' => 'conflict', 'ON DUPLICATE KEY' => 'conflict',
        'FETCH FIRST' => 'fetch', 'FETCH NEXT' => 'fetch', 'FOR UPDATE' => 'lock', 'FOR SHARE' => 'lock',
        'FOR NO KEY UPDATE' => 'lock', 'FOR KEY SHARE' => 'lock', 'LOCK IN SHARE MODE' => 'lock',
    ];

    // A word at the start of an expression or name is not a trailing clause.
    private const array EXPECT_OPERAND = SqlKeywords::OPERAND_PREFIXES + [
        ',' => true, '.' => true, ':' => true,
        '=' => true, '<' => true, '>' => true, '!' => true, '+' => true, '-' => true, '/' => true,
        '%' => true, '&' => true, '|' => true, '^' => true, '~' => true, '#' => true, '[' => true,
    ];
    private const array STRUCTURAL = SqlKeywords::CLAUSES + SqlKeywords::STATEMENTS
        + SqlKeywords::PHRASE_STARTS + SqlKeywords::DISJUNCTIONS + SqlKeywords::WINDOW_WORDS + [
            'SET' => true, 'FROM' => true, 'ON' => true, 'OFFSET' => true, ',' => true,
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

    /** Preserve possible literals only in templates. Never guess their meaning when editing a complete statement. */
    public static function checkDollarSyntax(string $sql, string $dialect, string $operation): void
    {
        if ($dialect === 'portable' && SqlLexicalRules::mayHaveDollarQuote($sql)) {
            self::assertPortable($sql, $operation);
        }
    }

    public static function assertPortable(string $sql, string $statement): void
    {
        if (!self::isPortable($sql)) {
            throw new \RuntimeException("Cannot compose SQL for '{$statement}' without a known dialect. "
                . 'Specify the dialect on the client or compile the mapper with --dialect.');
        }
    }

    /** A session can change sql_mode between compilation, preparation and execution. */
    public static function assertMySqlPolicyQuotes(string $sql, string $statement, bool $template = false): void
    {
        if (!SqlLexicalRules::hasBackslashQuotes($sql)) {
            return;
        }
        // Until specialization, #{name} is a mapper input, not a MySQL line comment.
        $scan = $template ? SqlScan::Fragments : SqlScan::Statement;
        foreach (SqlLexer::scan($sql, $scan, 'mysql', rejectEscapedQuotes: true) as $offset => $span) {
            if ($span === SqlLexer::AMBIGUOUS) {
                throw new \RuntimeException("Cannot apply policy for '{$statement}' at byte {$offset}. "
                    . 'MySQL/MariaDB quote boundaries depend on sql_mode (NO_BACKSLASH_ESCAPES or ANSI_QUOTES). '
                    . 'Bind the value or double the quote.');
            }
        }
    }

    /** All supported dialects must agree on the boundaries of quoted text and comments. */
    public static function isPortable(string $sql): bool
    {
        // All profiles recognize "-- ". Keep checking for incomplete quotes and blocks.
        if (!SqlLexicalRules::variesOnSqlite($sql) && !SqlLexicalRules::hasBackslashQuotes($sql)
            && !SqlLexicalRules::mayNest($sql) && !str_contains($sql, '#')
            && (!str_contains($sql, '--')
                || (strpbrk($sql, SqlScan::QUOTE_OR_BLOCK) === false && preg_match('/--\S/', $sql) === 0))) {
            return true;
        }
        $others = [
            SqlLexer::scan($sql, SqlScan::Statement, 'mysql'),
            SqlLexer::scan($sql, SqlScan::Statement, 'sqlite'),
        ];
        foreach (SqlLexer::scan($sql, SqlScan::Statement, 'standard') as $offset => $span) {
            foreach ($others as $other) {
                if ($span === SqlLexer::AMBIGUOUS || $other->key() !== $offset || $other->current() !== $span) {
                    return false;
                }
                $other->next();
            }
        }
        foreach ($others as $other) {
            if ($other->valid()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Expose SQL boundaries without interpreting punctuation inside quotes or comments.
     * A plain script has no mapper placeholders or special projection and grouping markers.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function codeMask(string $sql, string $dialect = 'portable', bool $mapper = true): string
    {
        $code = '';
        $start = 0;
        $mode = $mapper ? SqlScan::Spans : SqlScan::Statement;
        foreach (SqlLexer::scan($sql, $mode, $dialect) as $offset => $span) {
            if ($span === SqlLexer::AMBIGUOUS) {
                throw new \InvalidArgumentException("Unterminated SQL quote or comment at byte {$offset}");
            }
            $comment = self::isComment($span, $dialect, $mapper);
            $code .= substr($sql, $start, $offset - $start) . str_repeat($comment ? ' ' : 'x', strlen($span));
            $start = $offset + strlen($span);
        }
        return $code . substr($sql, $start);
    }

    private static function isComment(string $span, string $dialect, bool $mapper): bool
    {
        if ($span[0] !== '/') {
            return $span[0] === '#' || $span[0] === '-';
        }
        if ($mapper && ($span === SqlLexer::PROJECTION || $span === SqlLexer::GROUP_BY)) {
            return false;
        }
        // Mappers can be shared across providers. A seed script has one known dialect.
        return (!$mapper && $dialect !== 'mysql') || !SqlLexicalRules::isExecutableComment($span);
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
        self::checkDollarSyntax($sql, $dialect, 'statement');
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
     * @param iterable<int, string>|null $outerTokens Use the caller's token positions instead of byte offsets.
     * @return Positions
     */
    public static function clausePositions(
        string $sql,
        string $dialect = 'portable',
        ?string $operation = null,
        ?iterable $outerTokens = null,
    ): array {
        if ($operation !== null) {
            self::checkDollarSyntax($sql, $dialect, $operation);
        }
        $positions = [
            'set' => null, 'from' => null, 'where' => null, 'group' => null, 'having' => null,
            'window' => null, 'order' => null,
            'limit' => null, 'offset' => null, 'fetch' => null, 'lock' => null,
            'returning' => null, 'conflict' => null, 'setOperator' => null, 'whereDisjunction' => null,
        ];
        $pending = null;
        $start = $nameOffset = 0;
        $statement = null;
        $operand = true;
        $previous = null;
        $projection = $call = false;
        foreach ($outerTokens ?? SqlLexer::scan($sql, SqlScan::Tokens, $dialect) as $offset => $word) {
            $prev = $previous;
            $previous = $word;
            $expectsOperand = $operand;
            $operand = isset(self::EXPECT_OPERAND[$word]) || ($word === '*' && !$operand)
                || ($word === 'ALL' && $prev !== 'LIMIT');
            if ($word === '(') {
                // The outer token stream pairs each '(' directly with its ')'.
                // A parenthesized source after FROM or JOIN is not a window function.
                $call = !$expectsOperand;
            }
            if ($pending === null && $prev !== '.' && !isset(self::STRUCTURAL[$word])) {
                continue;
            }
            if ($word === SqlLexer::AMBIGUOUS && $operation !== null) {
                throw new AmbiguousSqlException("locate {$operation} in", $dialect, $offset);
            }
            if ($operation === 'ON CONFLICT' && $prev === 'INSERT' && $word === 'OR') {
                // SQLite can apply a second conflict algorithm to an unrelated unique index.
                throw new \RuntimeException('upsert cannot be combined with INSERT OR conflict resolution');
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
                // WINDOW can be a table alias immediately before OFFSET or a compound clause.
                if ($pending === 'WINDOW name' && $word !== 'AS'
                    && ($prev === 'OFFSET' || $prev === 'WINDOW' || isset(SqlKeywords::PHRASE_STARTS[$prev]))) {
                    $pending = $prev;
                    $start = $nameOffset;
                }
                if ($pending === 'OVER') {
                    // Only a call can introduce OVER. A derived table may also end in ") over":
                    // leave a following clause in the stream unless this is a window reference.
                    if ($word === '(' || self::windowName($word)) {
                        $pending = null;
                        $operand = false;
                        continue;
                    }
                } elseif ($pending === 'OFFSET') {
                    // SQLite also accepts OFFSET as an implicit column or table alias.
                    if (!in_array($word, ['FROM', 'WHERE', 'GROUP', 'ORDER', 'LIMIT', 'JOIN', ',', ';'], true)) {
                        $positions['offset'] ??= $start;
                    }
                } elseif ($pending === 'WINDOW') {
                    // WINDOW may itself be an alias. Do not consume a following WHERE or UNION.
                    if (self::windowName($word) || isset(SqlKeywords::PHRASE_STARTS[$word])) {
                        $nameOffset = $offset;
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

            if (isset(SqlKeywords::CLAUSES[$word])) {
                $key = SqlKeywords::CLAUSES[$word];
                if (!$expectsOperand || $key === 'where' || $key === 'setOperator') {
                    if ($operation === 'ON CONFLICT' && $key === 'returning' && $positions['returning'] !== null) {
                        throw new \RuntimeException('SQL already contains RETURNING');
                    }
                    $positions[$key] ??= $offset;
                    $operand = true;
                }
            } elseif ($statement === null && isset(SqlKeywords::STATEMENTS[$word])) {
                $statement = $word;
            } elseif ($word === 'OVER' && $prev === ')' && $call) {
                $pending = 'OVER';
            } elseif (isset(SqlKeywords::PHRASE_STARTS[$word]) || ($word === 'ON' && $statement === 'INSERT')
                || (!$expectsOperand && ($word === 'OFFSET' || $word === 'WINDOW'))) {
                $pending = $word;
                $start = $offset;
                $operand = $word === 'ON' || $word === 'OFFSET';
            } elseif ($positions['where'] !== null && isset(SqlKeywords::DISJUNCTIONS[$word])) {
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
        if ($operation === 'ON CONFLICT' && $statement !== 'INSERT') {
            throw new \RuntimeException($previous === null ? 'Empty SQL' : 'upsert requires an outer INSERT');
        }
        if ($operation === 'WHERE' && $positions['setOperator'] === null && ($statement === null || $statement === 'INSERT')) {
            throw new \RuntimeException("Cannot locate WHERE without an outer SELECT, UPDATE or DELETE in {$dialect} SQL");
        }
        return $positions;
    }

    private static function windowName(string $token): bool
    {
        // Tokens uses a single double quote for a quoted identifier. DML retains the delimiters.
        if (isset(self::STRUCTURAL[$token])) {
            return $token === 'OFFSET' || isset(SqlKeywords::WINDOW_WORDS[$token]);
        }
        return str_contains(SqlLexer::IDENTIFIER_START . '"`[$', $token[0]) || ord($token[0]) >= 128;
    }

    /** @param Positions $positions */
    public static function endOfWhere(array $positions): ?int
    {
        return self::firstTopLevelPos([
            $positions['group'], $positions['having'], $positions['window'], $positions['order'], $positions['limit'],
            $positions['offset'], $positions['fetch'], $positions['lock'], $positions['returning'],
        ]);
    }

    /** @param Positions $positions */
    public static function endOfSet(array $positions): ?int
    {
        return self::firstTopLevelPos([$positions['from'], $positions['where'], self::endOfWhere($positions)]);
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
