<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @phpstan-import-type Positions from SqlBoundaries */
final class SqlClauses
{
    /**
     * @internal In a simple projection or equality these bare SQL values have
     * the same lexical shape as an identifier. A qualifier disambiguates a column.
     */
    public static function isColumn(string $token, bool $qualified = false): bool
    {
        $name = strtoupper($token);
        return SqlLexer::identifier($name) === $name && ($qualified || !isset(SqlIdentifiers::BARE_VALUES[$name]));
    }

    /**
     * @internal Only a complete list of simple bindings, without other predicates or expressions.
     * @param list<string> $tokens
     * @return array<string, string>|null
     */
    public static function boundEqualities(array $tokens, string $separator, ?string $qualifier = null): ?array
    {
        $pairs = $seen = [];
        // Consume only complete "column = :binding" terms. Even a trailing AND is ambiguous.
        $i = 0;
        do {
            $column = $tokens[$i++] ?? '';
            $qualified = $column === $qualifier && ($tokens[$i] ?? '') === '.';
            if ($qualified) {
                ++$i;
                $column = $tokens[$i++] ?? '';
            }
            $operator = $tokens[$i++] ?? '';
            $binding = $tokens[$i++] ?? '';
            $name = strtoupper($column);
            if (isset($seen[$name]) || !self::isColumn($name, $qualified)
                || $operator !== '=' || !str_starts_with($binding, ':') || $binding === ':') {
                return null;
            }
            $seen[$name] = true;
            $pairs[$column] = substr($binding, 1);
            if (!isset($tokens[$i])) {
                return $pairs;
            }
        } while (strtoupper($tokens[$i++]) === $separator);
        return null;
    }

    /**
     * @return \Generator<int, string> Only complete, unquoted marker comments.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    private static function projectionMarkers(string $sql, string $dialect): \Generator
    {
        SqlBoundaries::checkDollarSyntax($sql, $dialect, 'projection');
        foreach (SqlLexer::scan($sql, SqlScan::Spans, $dialect) as $offset => $span) {
            if ($span === SqlLexer::PROJECTION || $span === SqlLexer::GROUP_BY) {
                yield $offset => $span;
            }
        }
    }

    /**
     * @internal
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function hasProjection(string $sql, string $dialect = 'portable'): bool
    {
        foreach (self::projectionMarkers($sql, $dialect) as $marker) {
            if ($marker === SqlLexer::PROJECTION) {
                return true;
            }
        }
        return false;
    }

    /**
     * @internal
     * @param list<string> $select
     * @param list<string> $group
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function applyProjection(string $sql, array $select, array $group, string $dialect = 'portable'): string
    {
        $columns = implode(', ', $select);
        $groupBy = $group === [] ? '' : 'GROUP BY ' . implode(', ', $group);
        $projected = $grouped = false;
        $result = '';
        $start = 0;
        foreach (self::projectionMarkers($sql, $dialect) as $offset => $marker) {
            $result .= substr($sql, $start, $offset - $start);
            $start = $offset + strlen($marker);
            // A comment can be the only separator between two SQL tokens.
            if ($offset > 0 && !ctype_space($sql[$offset - 1])) {
                $result .= ' ';
            }
            if ($marker === SqlLexer::PROJECTION) {
                $projected = true;
                $result .= $columns;
            } else {
                $grouped = true;
                $result .= $groupBy;
            }
            if (isset($sql[$start]) && !ctype_space($sql[$start]) && !str_contains(',);', $sql[$start])) {
                $result .= ' ';
            }
        }
        if (!$projected) {
            throw new \RuntimeException('Projection placeholder not found in SQL');
        }
        if (!$grouped && $group !== []) {
            throw new \RuntimeException('Projection groupBy placeholder not found in SQL');
        }
        return $result . substr($sql, $start);
    }

    /**
     * @internal Compose the final SQL without acquiring a lock or inspecting transaction state.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function appendLockClause(string $sql, string $lock, string $context, string $dialect = 'portable'): string
    {
        $sql = SqlBoundaries::statementBody($sql, $dialect);
        if ($sql === '') {
            throw new \RuntimeException("Empty SQL for {$context}");
        }
        // A raw SQL fragment can end in a line comment, even after the mapper was compiled.
        return $sql . "\n" . $lock;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function appendWhereClause(string $sql, string $clause, string $dialect = 'portable'): string
    {
        return self::appendConjunct($sql, self::conjunct(trim($clause), $dialect), $dialect);
    }

    /**
     * @internal For predicates already prepared by conjunct() or joinConditions().
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function appendConjunct(string $sql, string $clause, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        $clause = trim($clause);
        if ($sql === '' || $clause === '') {
            return $sql;
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect, 'WHERE');
        if ($positions['setOperator'] !== null) {
            throw new \RuntimeException(
                'Cannot append WHERE clause to top-level UNION/INTERSECT/EXCEPT query; apply filter in each branch'
            );
        }
        return self::insertConjunct($sql, $clause, $positions, $dialect);
    }

    /**
     * @param Positions $positions
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    private static function insertConjunct(string $sql, string $clause, array $positions, string $dialect): string
    {
        $cut = SqlBoundaries::endOfWhere($positions);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $where = $positions['where'];
        $hasWhere = $where !== null && ($cut === null || $where < $cut);
        if ($hasWhere) {
            $or = $positions['whereDisjunction'];
            if ($or !== null && ($cut === null || $or < $cut)) {
                $start = $where + 5;
                $head = substr($head, 0, $start) . ' ' . self::parenthesize(substr($head, $start), $dialect);
            }
        }
        return SqlBoundaries::beforeClause($head, ' ', $dialect) . ($hasWhere ? 'AND ' : 'WHERE ')
            . ($tail === '' ? $clause : SqlBoundaries::beforeClause($clause, ' ', $dialect) . ltrim($tail));
    }

    /**
     * @internal
     * @param string[] $conditions
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function joinConditions(array $conditions, string $dialect = 'portable'): string
    {
        $parts = [];
        foreach ($conditions as $condition) {
            $parts[] = self::conjunct($condition, $dialect);
        }
        return implode(' AND ', $parts);
    }

    /**
     * @internal Prepare a complete predicate once, before appending any later conditions.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function conjunct(string $condition, string $dialect): string
    {
        self::assertPredicate($condition, $dialect);
        return self::hasDisjunction($condition, $dialect)
            ? self::parenthesize($condition, $dialect)
            : SqlBoundaries::beforeClause($condition, '', $dialect);
    }

    /**
     * @internal
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function assertPredicate(string $condition, string $dialect = 'portable'): void
    {
        SqlBoundaries::checkDollarSyntax($condition, $dialect, 'predicate');
        if (preg_match('/\b(?:UNION|INTERSECT|EXCEPT)\b/i', $condition) !== 1) {
            return;
        }
        $modes = $dialect === 'portable' ? SqlLexicalRules::distinctModes($condition, SqlLexicalRules::MODES) : [$dialect];
        foreach ($modes as $mode) {
            if (SqlBoundaries::clausePositions($condition, $mode, 'predicate')['setOperator'] !== null) {
                throw new \InvalidArgumentException('A SQL predicate cannot contain a top-level UNION, INTERSECT or EXCEPT');
            }
        }
    }

    /**
     * AND binds more tightly than OR and MySQL XOR on either side of a new filter.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    private static function hasDisjunction(string $sql, string $dialect): bool
    {
        if (preg_match('/\b(?:XOR|OR)\b|\|\|/i', $sql) === 0) {
            return false;
        }
        foreach (SqlLexer::scan($sql, SqlScan::Tokens, $dialect) as $offset => $word) {
            if ($word === SqlLexer::AMBIGUOUS) {
                throw new AmbiguousSqlException('group predicates in', $dialect, $offset);
            }
            if (isset(SqlKeywords::DISJUNCTIONS[$word])) {
                return true;
            }
        }
        return false;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    private static function parenthesize(string $predicate, string $dialect): string
    {
        return '(' . SqlBoundaries::beforeClause(ltrim($predicate), '', $dialect) . ')';
    }

    /**
     * @internal The keyset predicate and the outer sort must describe the same sequence.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function assertKeysetSource(string $sql, string $dialect = 'portable'): void
    {
        if (preg_match('/\b(?:ORDER|OFFSET|FETCH|LIMIT|UNION|INTERSECT|EXCEPT)\b/i', $sql) !== 1) {
            return;
        }
        self::assertKeysetPositions(SqlBoundaries::clausePositions($sql, $dialect, 'keyset'));
    }

    /** @param Positions $positions */
    private static function assertKeysetPositions(array $positions): void
    {
        if ($positions['order'] !== null) {
            throw new \RuntimeException('Keyset pagination defines its own ORDER BY');
        }
        if ($positions['limit'] !== null || $positions['offset'] !== null || $positions['fetch'] !== null) {
            throw new \RuntimeException('Use keyset limit() instead of an outer LIMIT, OFFSET or FETCH');
        }
        if ($positions['setOperator'] !== null) {
            throw new \RuntimeException('Wrap UNION/INTERSECT/EXCEPT in a subquery for keyset pagination');
        }
    }

    /**
     * @internal Generated keysets supply a grouped conjunct and the complete list of sort terms.
     * Locate all insertion points before adding the cursor SQL.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function applyKeyset(
        string $sql,
        ?string $predicate,
        string $order,
        ?int $limit,
        string $dialect,
    ): string {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $positions = SqlBoundaries::clausePositions($sql, $dialect, $predicate === null ? 'ORDER BY' : 'WHERE');
        self::assertKeysetPositions($positions);
        return self::insertOrder($sql, $order, $positions, $dialect, $predicate, $limit);
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function hasTopLevelSetOperator(string $sql, string $dialect = 'portable'): bool
    {
        return SqlBoundaries::clausePositions($sql, $dialect)['setOperator'] !== null;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function hasTopLevelRowLock(string $sql, string $dialect = 'portable'): bool
    {
        return SqlBoundaries::clausePositions($sql, $dialect)['lock'] !== null;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function hasTopLevelReturning(string $sql, string $dialect = 'portable'): bool
    {
        return stripos($sql, 'returning') !== false && SqlBoundaries::clausePositions($sql, $dialect)['returning'] !== null;
    }

    /**
     * @internal Validate the statement and locate an optional RETURNING before inserting a conflict clause.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function conflictInsertionPoint(string $sql, string $dialect): ?int
    {
        $positions = SqlBoundaries::clausePositions($sql, $dialect, 'ON CONFLICT');
        if ($positions['conflict'] !== null) {
            throw new \RuntimeException('upsert is not allowed when SQL already contains conflict clause');
        }
        return $positions['returning'];
    }

    /**
     * @internal Insert an already compiled clause before an optional RETURNING and terminator.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function appendConflictClause(string $sql, string $clause, string $dialect = 'portable'): string
    {
        $cut = self::conflictInsertionPoint($sql, $dialect);
        $end = str_ends_with(rtrim($sql), ';') ? ';' : '';
        $body = SqlBoundaries::statementBody($sql, $dialect);
        if ($cut === null) {
            return SqlBoundaries::beforeClause($body, ' ', $dialect) . $clause . $end;
        }
        return SqlBoundaries::beforeClause(substr($body, 0, $cut), ' ', $dialect) . $clause . ' ' . substr($body, $cut) . $end;
    }

    /**
     * @internal ON CONFLICT DO UPDATE can change an existing row without inserting the attempted key.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function hasConflictUpdate(string $sql, string $dialect = 'standard'): bool
    {
        if (stripos($sql, 'conflict') === false || stripos($sql, 'update') === false) {
            return false;
        }
        $positions = SqlBoundaries::clausePositions($sql, $dialect);
        return $positions['conflict'] !== null && $positions['set'] !== null && $positions['set'] > $positions['conflict'];
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function appendReturningClause(string $sql, string $columns, string $dialect = 'portable'): string
    {
        // A text substitution or a dynamic branch can introduce a clause after parsing.
        if (self::hasTopLevelReturning($sql, $dialect)) {
            throw new \RuntimeException('returning attribute is not allowed when SQL already contains RETURNING');
        }
        return SqlBoundaries::beforeClause($sql, ' ', $dialect) . 'RETURNING ' . $columns;
    }

    /**
     * @param array<int, mixed> $orders Validated at the public SQL boundary.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function appendOrderByClauses(string $sql, array $orders, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        if ($sql === '' || $orders === []) {
            return $sql;
        }

        $normalized = [];
        foreach ($orders as $idx => $order) {
            if (!is_string($order) && !$order instanceof \Stringable) {
                throw new \RuntimeException("ORDER BY clause at index {$idx} must be stringable");
            }
            $part = trim((string)$order);
            if ($part !== '') {
                $normalized[] = $part;
            }
        }
        if ($normalized === []) {
            return $sql;
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect, 'ORDER BY');
        return self::insertOrder($sql, implode(', ', $normalized), $positions, $dialect);
    }

    /**
     * @param Positions $positions
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    private static function insertOrder(
        string $sql,
        string $order,
        array $positions,
        string $dialect,
        ?string $predicate = null,
        ?int $limit = null,
    ): string {
        $cut = SqlBoundaries::firstTopLevelPos([
            $positions['limit'],
            $positions['offset'],
            $positions['fetch'],
            $positions['lock'],
            $positions['returning'],
        ]);
        $hasOrderBy = $positions['order'] !== null && ($cut === null || $positions['order'] < $cut);

        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);

        if ($predicate !== null) {
            // Removing the suffix leaves the WHERE boundaries in the original coordinate system.
            $head = self::insertConjunct($head, $predicate, $positions, $dialect);
        }
        $prefix = $hasOrderBy ? SqlBoundaries::beforeClause($head, '', $dialect) . ', ' : SqlBoundaries::beforeClause($head, ' ', $dialect) . 'ORDER BY ';
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        $ordered = $prefix . $order;
        return ($limit === null ? $ordered : self::withBounds($ordered, $limit, null, $dialect)) . $tail;
    }

    /**
     * Fill only missing bounds in one scan. An explicit LIMIT or FETCH wins over the page size.
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function appendPageBounds(
        string $sql,
        ?int $limit = null,
        ?int $offset = null,
        string $dialect = 'portable',
    ): string {
        if ($limit === null && $offset === null) {
            return $sql;
        }
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect, $limit === null ? 'OFFSET' : 'LIMIT');
        if ($positions['offset'] !== null) {
            $offset = null;
        }
        if ($positions['limit'] !== null || $positions['fetch'] !== null) {
            $limit = null;
        } elseif ($offset !== null) {
            // MySQL and SQLite require a LIMIT before a standalone OFFSET.
            $limit ??= PHP_INT_MAX;
        }
        if ($limit === null && $offset === null) {
            return $sql;
        }

        $cut = SqlBoundaries::firstTopLevelPos([
            $positions['offset'], $positions['fetch'], $positions['lock'], $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : ' ' . substr($sql, $cut);
        return self::withBounds($head, $limit, $offset, $dialect) . $tail;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    private static function withBounds(string $head, ?int $limit, ?int $offset, string $dialect): string
    {
        $bounds = $limit === null ? '' : 'LIMIT ' . max(0, $limit);
        if ($offset !== null) {
            $bounds .= ($bounds === '' ? '' : ' ') . 'OFFSET ' . max(0, $offset);
        }
        return SqlBoundaries::beforeClause($head, ' ', $dialect) . $bounds;
    }

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $dialect */
    public static function appendSetAssignment(string $sql, string $assignment, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        $assignment = trim($assignment);
        if ($sql === '' || $assignment === '') {
            return $sql;
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect, 'SET');
        if ($positions['set'] === null) {
            throw new \RuntimeException('Cannot append assignment without an outer UPDATE SET');
        }
        $cut = SqlBoundaries::endOfSet($positions);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : ' ' . substr($sql, $cut);
        $head = SqlBoundaries::beforeClause($head, '', $dialect);
        return $head . (str_ends_with($head, ',') ? ' ' : ', ') . $assignment . $tail;
    }

    /**
     * @internal
     * @param array<string, string> $values Policy column => SQL expression
     * @param 'portable'|'standard'|'mysql'|'sqlite' $dialect
     */
    public static function applyInsertPolicy(string $sql, array $values, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        if ($values === []) {
            return $sql;
        }
        if (str_contains($sql, ';')) {
            SqlBoundaries::statementBody($sql, $dialect);
        }
        SqlBoundaries::checkDollarSyntax($sql, $dialect, 'insert policy');
        $valueExpr = implode(', ', $values);

        // Only the outer list and tuple parentheses are tokens. Stop before
        // ON CONFLICT, ON DUPLICATE KEY or RETURNING can introduce more pairs.
        $insert = false;
        $into = false;
        $columnsStart = null;
        $columnsEnd = null;
        $inValues = false;
        $tail = false;
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, SqlScan::Tokens, $dialect) as $offset => $token) {
            if ($token === SqlLexer::AMBIGUOUS) {
                throw new AmbiguousSqlException('apply INSERT policy to', $dialect, $offset);
            }
            if ($inValues && isset(SqlKeywords::SET_OPERATORS[$token])) {
                throw new \RuntimeException("INSERT policies cannot cover rows from {$token} after VALUES");
            }
            if ($tail) {
                continue;
            }
            if (!$insert) {
                $insert = $token === 'INSERT';
                continue;
            }
            if (!$into) {
                $into = $token === 'INTO';
                continue;
            }
            if (!$inValues) {
                if (in_array($token, ['SELECT', 'SET', 'DEFAULT'], true)) {
                    break;
                }
                if ($token === '(') {
                    $columnsStart = $offset + 1;
                } elseif ($token === ')') {
                    $columnsEnd = $offset;
                } elseif ($token === 'VALUES' || $token === 'VALUE') {
                    if ($columnsStart === null || $columnsEnd === null) {
                        break;
                    }
                    // SQLite silently keeps the first value when a column occurs twice.
                    $columns = substr($sql, $columnsStart, $columnsEnd - $columnsStart);
                    $reserved = array_change_key_case($values, CASE_UPPER);
                    foreach (SqlLexer::scan($columns, SqlScan::Columns, $dialect) as $name) {
                        if (isset($reserved[$name])) {
                            throw new \RuntimeException("INSERT already specifies policy column '" . strtolower($name) . "'");
                        }
                    }
                    $inValues = true;
                    $out = substr($sql, 0, $columnsEnd) . ', ' . implode(', ', array_keys($values));
                    $start = $columnsEnd;
                }
                continue;
            }
            if ($token === ')') {
                $out .= substr($sql, $start, $offset - $start) . ', ' . $valueExpr;
                $start = $offset;
            } elseif ($token !== '(' && $token !== ',' && $token !== 'ROW') {
                $tail = true;
            }
        }
        if (!$inValues || $start === $columnsEnd) {
            throw new \RuntimeException('Insert policies require INSERT INTO table (columns) VALUES (expressions)');
        }
        return $out . substr($sql, $start);
    }
}
