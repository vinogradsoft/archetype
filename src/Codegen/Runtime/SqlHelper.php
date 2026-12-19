<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

use Archetype\Database\Client;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Database\TransactionScope;
use Archetype\Query\BindableQuery;

final class SqlHelper
{
    private const int MAX_IDENTIFIER_TEXT_PARAM_LENGTH = 8192;
    private const int MAX_IDENTIFIER_EXPR_DEPTH = 32;

    /**
     * Runtime capability guard. No-op for legacy/custom clients that do not expose capabilities.
     */
    public static function assertClientFeature(
        Client $client,
        string $feature,
        string $context = ''
    ): void {
        if (!$client instanceof ProviderCapabilitiesProvider) {
            return;
        }
        $client->providerCapabilities()->assertFeature($feature, $context !== '' ? $context : null);
    }

    /**
     * Validate and return a single identifier expression (safe for raw SQL).
     */
    public static function identifier(string|\Stringable $value): string
    {
        if (is_object($value)) {
            $value = (string)$value;
        }
        $value = trim($value);
        self::assertIdentifierList($value);
        return $value;
    }

    /**
     * Validate and return a comma-separated identifier list (safe for raw SQL).
     * @param string|\Stringable|array<array-key, string|\Stringable> $value
     */
    public static function identifierList(string|\Stringable|array $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::identifier($item);
            }
            return implode(', ', $parts);
        }
        return self::identifier($value);
    }

    /**
     * Alias for identifierList, useful for ORDER BY.
     * @param string|\Stringable|array<array-key, string|\Stringable> $value
     */
    public static function orderBy(string|\Stringable|array $value): string
    {
        return self::identifierList($value);
    }

    /**
     * Alias for identifierList, useful for SELECT lists.
     * @param string|\Stringable|array<array-key, string|\Stringable> $value
     */
    public static function selectList(string|\Stringable|array $value): string
    {
        return self::identifierList($value);
    }

    /**
     * Resolve a user-facing key through an allowlist and return validated SQL identifier fragment.
     *
     * @param array<string|int, string|\Stringable> $allowlist external key -> safe SQL fragment
     */
    public static function identifierFromAllowlist(
        string|\Stringable $key,
        array $allowlist,
        string $context = 'identifier'
    ): string {
        $context = self::normalizeAllowlistContext($context);
        $resolvedAllowlist = self::normalizeIdentifierAllowlist($allowlist, $context);
        $resolvedKey = self::normalizeAllowlistKey($key);

        return self::resolveIdentifierAllowlistKey($resolvedKey, $resolvedAllowlist, $context);
    }

    /**
     * Resolve multiple user-facing keys through an allowlist and join validated fragments with ", ".
     *
     * @param array<int, string|\Stringable> $keys
     * @param array<string|int, string|\Stringable> $allowlist external key -> safe SQL fragment
     */
    public static function identifierListFromAllowlist(
        array $keys,
        array $allowlist,
        string $context = 'identifier'
    ): string {
        $context = self::normalizeAllowlistContext($context);
        if ($keys === []) {
            throw new \RuntimeException("{$context} allowlist key list is empty");
        }

        $resolvedAllowlist = self::normalizeIdentifierAllowlist($allowlist, $context);
        $parts = [];
        foreach ($keys as $idx => $key) {
            if (!self::isStringable($key)) {
                throw new \RuntimeException("{$context} allowlist key at index {$idx} must be stringable");
            }
            $resolvedKey = self::normalizeAllowlistKey((string)$key);
            $parts[] = self::resolveIdentifierAllowlistKey($resolvedKey, $resolvedAllowlist, $context);
        }

        return implode(', ', $parts);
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
        foreach (SqlLexer::scan($sql, 'parameters', 'mysql') as $offset => $name) {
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
     * Parse portable comments before collecting mapper parameters. The planner
     * then specializes ambiguous operators for each supported comment style.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function stripLineComments(string $sql, string $dialect = 'portable'): string
    {
        if (!str_contains($sql, '--') && ($dialect !== 'mysql' || !str_contains($sql, '#'))) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, 'comments', $dialect) as $offset => $comment) {
            $out .= substr($sql, $start, $offset - $start) . ' ';
            $start = $offset + strlen($comment);
        }
        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    private static function plainCode(string $sql, string $dialect): bool
    {
        return strpbrk($sql, "'\"`/$-") === false && ($dialect !== 'mysql' || !str_contains($sql, '#'));
    }

    /**
     * Apply a transformation only between quoted literals, identifiers and comments.
     * @internal
     * @param 'portable'|'standard'|'mysql' $dialect
     * @param callable(string):string $transform
     */
    public static function mapSqlCode(string $sql, callable $transform, string $dialect = 'portable'): string
    {
        return self::plainCode($sql, $dialect) ? $transform($sql) : self::mapSpans($sql, $transform, $dialect);
    }

    /**
     * @param 'portable'|'standard'|'mysql' $dialect
     * @param callable(string):string $transform
     */
    private static function mapSpans(string $sql, callable $transform, string $dialect): string
    {
        $out = '';
        $pos = 0;
        foreach (SqlLexer::scan($sql, 'spans', $dialect) as $offset => $span) {
            if ($pos < $offset) {
                $out .= $transform(substr($sql, $pos, $offset - $pos));
            }
            $out .= $span;
            $pos = $offset + strlen($span);
        }
        return $pos === strlen($sql) ? $out : $out . $transform(substr($sql, $pos));
    }

    /**
     * @return \Generator<int, string> Only complete, unquoted marker comments.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    private static function projectionMarkers(string $sql, string $dialect): \Generator
    {
        foreach (SqlLexer::scan($sql, 'spans', $dialect) as $offset => $span) {
            if ($span === SqlLexer::PROJECTION || $span === SqlLexer::GROUP_BY) {
                yield $offset => $span;
            }
        }
    }

    /**
     * @internal
     * @param 'portable'|'standard'|'mysql' $dialect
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
     * @param 'portable'|'standard'|'mysql' $dialect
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
     * Collapse SQL whitespace without changing the contents of quoted spans.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function normalizeSql(string $sql, string $dialect = 'portable'): string
    {
        // An optional branch can leave just a comment, e.g. an omitted foreach item.
        if ((str_contains($sql, '/*') || str_contains($sql, '--')) && trim(SqlBoundaries::codeMask($sql, $dialect)) === '') {
            return '';
        }
        // Isolated ASCII spaces need no rewriting, even inside quotes.
        if (preg_match('/\s{2}|[^\S ]/', $sql) === 0) {
            return trim($sql);
        }
        // Leave dialect-specific line boundaries to the server. A collapsed newline can
        // turn a predicate into part of a PostgreSQL --comment or a MySQL # comment.
        if ((str_contains($sql, "\n") || str_contains($sql, "\r")) && SqlBoundaries::mayContainLineComment($sql)) {
            return trim($sql);
        }

        return trim(self::plainCode($sql, $dialect)
            ? self::collapseSpaces($sql)
            : self::mapSpans($sql, self::collapseSpaces(...), $dialect));
    }

    private static function collapseSpaces(string $part): string
    {
        return preg_replace('/\s+/', ' ', $part)
            ?? throw new \RuntimeException('Cannot normalize SQL whitespace: ' . preg_last_error_msg());
    }

    /**
     * @internal Both lock clauses are compiled from the validated mapping.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function appendLock(
        Client $client,
        TransactionScope $scope,
        string $sql,
        string $context,
        string $lock,
        ?string $shareMode = null,
        string $dialect = 'portable',
    ): string {
        if ($client instanceof ProviderCapabilitiesProvider) {
            $capabilities = $client->providerCapabilities();
            $capabilities->assertFeature(ProviderCapabilities::FEATURE_LOCKS, $context);
            $capabilities->assertFeature(ProviderCapabilities::FEATURE_TRANSACTIONS, $context);
            if ($shareMode !== null && $capabilities->usesLockInShareMode) {
                $lock = $shareMode;
            }
        }
        $scope->assertLock($context);
        return self::appendLockClause($sql, $lock, $context, $dialect);
    }

    /**
     * @internal Compose the final SQL without acquiring a lock or inspecting transaction state.
     * @param 'portable'|'standard'|'mysql' $dialect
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

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function appendWhereClause(string $sql, string $clause, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        $clause = trim($clause);
        if ($sql === '' || $clause === '') {
            return $sql;
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect);
        if ($positions['setOperator'] !== null) {
            throw new \RuntimeException(
                'Cannot append WHERE clause to top-level UNION/INTERSECT/EXCEPT query; apply filter in each branch'
            );
        }
        $cut = SqlBoundaries::firstTopLevelPos([
            $positions['group'], $positions['having'], $positions['window'], $positions['order'],
            $positions['limit'],
            $positions['offset'], $positions['fetch'], $positions['lock'], $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $where = $positions['where'];
        $hasWhere = $where !== null && ($cut === null || $where < $cut);
        if ($hasWhere) {
            $head = self::groupDisjunction($head, $where + 5, $dialect);
            $clause = self::groupDisjunction($clause, 0, $dialect);
        }
        return SqlBoundaries::beforeClause($head, ' ', $dialect) . ($hasWhere ? 'AND ' : 'WHERE ')
            . ($tail === '' ? $clause : SqlBoundaries::beforeClause($clause, ' ', $dialect) . ltrim($tail));
    }

    /**
     * @internal
     * @param string[] $conditions
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function joinConditions(array $conditions, string $dialect = 'portable'): string
    {
        $group = count($conditions) > 1;
        $sql = '';
        foreach ($conditions as $condition) {
            if ($sql !== '') {
                $sql = SqlBoundaries::beforeClause($sql, ' ', $dialect) . 'AND ';
            }
            $sql .= $group ? self::groupDisjunction($condition, 0, $dialect) : $condition;
        }
        return SqlBoundaries::beforeClause($sql, '', $dialect);
    }

    /**
     * AND binds more tightly than OR and MySQL XOR on either side of a new filter.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    private static function groupDisjunction(string $sql, int $start = 0, string $dialect = 'portable'): string
    {
        if (preg_match('/\bX?OR\b|\|\|/i', $sql, offset: $start) !== 1) {
            return $sql;
        }
        $predicate = substr($sql, $start);
        foreach (SqlLexer::scan($predicate, 'tokens', $dialect) as $word) {
            if ($word === 'OR' || $word === 'XOR' || $word === '||') {
                $prefix = $start === 0 ? '' : substr($sql, 0, $start) . ' ';
                return $prefix . '(' . SqlBoundaries::beforeClause(ltrim($predicate), '', $dialect) . ')';
            }
        }

        return $sql;
    }

    /**
     * @internal The keyset predicate and the outer sort must describe the same sequence.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function assertKeysetSource(string $sql, string $dialect = 'portable'): void
    {
        if (preg_match('/\b(?:ORDER|OFFSET|FETCH|LIMIT|UNION|INTERSECT|EXCEPT)\b/i', $sql) !== 1) {
            return;
        }
        $positions = SqlBoundaries::clausePositions($sql, $dialect);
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

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function hasTopLevelSetOperator(string $sql, string $dialect = 'portable'): bool
    {
        return SqlBoundaries::clausePositions($sql, $dialect)['setOperator'] !== null;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function hasTopLevelRowLock(string $sql, string $dialect = 'portable'): bool
    {
        return SqlBoundaries::clausePositions($sql, $dialect)['lock'] !== null;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function hasTopLevelReturning(string $sql, string $dialect = 'portable'): bool
    {
        return stripos($sql, 'returning') !== false && SqlBoundaries::clausePositions($sql, $dialect)['returning'] !== null;
    }

    public static function hasTopLevelConflict(string $sql): bool
    {
        return SqlBoundaries::clausePositions($sql)['conflict'] !== null;
    }

    /**
     * @internal Insert an already compiled clause before an optional RETURNING and terminator.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function appendConflictClause(string $sql, string $clause, string $dialect = 'portable'): string
    {
        $positions = SqlBoundaries::clausePositions($sql, $dialect);
        if ($positions['conflict'] !== null) {
            throw new \RuntimeException('upsert is not allowed when SQL already contains conflict clause');
        }
        $end = str_ends_with(rtrim($sql), ';') ? ';' : '';
        $body = SqlBoundaries::statementBody($sql, $dialect);
        $cut = $positions['returning'];
        if ($cut === null) {
            return $body . ' ' . $clause . $end;
        }
        return rtrim(substr($body, 0, $cut)) . ' ' . $clause . ' ' . substr($body, $cut) . $end;
    }

    /** @internal ON CONFLICT DO UPDATE can change an existing row without inserting the attempted key. */
    public static function hasConflictUpdate(string $sql): bool
    {
        if (stripos($sql, 'conflict') === false || stripos($sql, 'update') === false) {
            return false;
        }
        $positions = SqlBoundaries::clausePositions($sql, 'standard');
        return $positions['conflict'] !== null && $positions['set'] !== null && $positions['set'] > $positions['conflict'];
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function appendReturningClause(string $sql, string $columns, string $dialect = 'portable'): string
    {
        return SqlBoundaries::beforeClause($sql, ' ', $dialect) . 'RETURNING ' . $columns;
    }

    /**
     * @param array<int, string|\Stringable> $orders
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function appendOrderByClauses(string $sql, array $orders, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        if ($sql === '' || $orders === []) {
            return $sql;
        }

        $normalized = [];
        foreach ($orders as $idx => $order) {
            if (!self::isStringable($order)) {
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

        $positions = SqlBoundaries::clausePositions($sql, $dialect);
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

        $prefix = $hasOrderBy ? SqlBoundaries::beforeClause($head, '', $dialect) . ', ' : SqlBoundaries::beforeClause($head, ' ', $dialect) . 'ORDER BY ';
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return $prefix . implode(', ', $normalized) . $tail;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function appendLimitClause(string $sql, int $limit, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $limit = max(0, $limit);

        $positions = SqlBoundaries::clausePositions($sql, $dialect);
        if ($positions['limit'] !== null || $positions['fetch'] !== null) {
            return $sql;
        }

        $cut = SqlBoundaries::firstTopLevelPos([
            $positions['offset'],
            $positions['lock'],
            $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return SqlBoundaries::beforeClause($head, ' ', $dialect) . 'LIMIT ' . $limit . $tail;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function appendOffsetClause(string $sql, int $offset, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $offset = max(0, $offset);

        $positions = SqlBoundaries::clausePositions($sql, $dialect);
        if ($positions['offset'] !== null) {
            return $sql;
        }

        $cut = SqlBoundaries::firstTopLevelPos([
            $positions['fetch'],
            $positions['lock'],
            $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        $limit = $positions['limit'] === null && $positions['fetch'] === null ? 'LIMIT ' . PHP_INT_MAX . ' ' : '';
        return SqlBoundaries::beforeClause($head, ' ', $dialect) . $limit . 'OFFSET ' . $offset . $tail;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function appendSetAssignment(string $sql, string $assignment, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        $assignment = trim($assignment);
        if ($sql === '' || $assignment === '') {
            return $sql;
        }

        $positions = SqlBoundaries::clausePositions($sql, $dialect);
        if ($positions['set'] === null) {
            return $sql;
        }
        $cut = SqlBoundaries::firstTopLevelPos([
            $positions['from'], $positions['where'], $positions['group'], $positions['having'],
            $positions['order'], $positions['limit'], $positions['offset'], $positions['fetch'],
            $positions['lock'], $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : ' ' . substr($sql, $cut);
        $head = SqlBoundaries::beforeClause($head, '', $dialect);
        return $head . (str_ends_with($head, ',') ? ' ' : ', ') . $assignment . $tail;
    }

    /**
     * @internal
     * @param array<string, string> $values Policy column => SQL expression
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function applyInsertPolicy(string $sql, array $values, string $dialect = 'portable'): string
    {
        $sql = trim($sql);
        if ($values === []) {
            return $sql;
        }
        $valueExpr = implode(', ', $values);

        // Only the outer list and tuple parentheses are tokens. Stop before
        // ON CONFLICT, ON DUPLICATE KEY or RETURNING can introduce more pairs.
        $insert = false;
        $into = false;
        $columnsStart = null;
        $columnsEnd = null;
        $inValues = false;
        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, 'tokens', $dialect) as $offset => $token) {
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
                    foreach (SqlLexer::scan($columns, 'columns', $dialect) as $name) {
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
                break;
            }
        }
        if (!$inValues || $start === $columnsEnd) {
            throw new \RuntimeException('Insert policies require INSERT INTO table (columns) VALUES (expressions)');
        }
        return $out . substr($sql, $start);
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function applyWhere(string $sql, string $dialect = 'portable'): string
    {
        [$head, $sql, $tail] = SqlBoundaries::fragmentEdges($sql, $dialect);
        while (preg_match('/^(?:AND|OR)(?![\w$])\s*/i', $sql, $match) === 1) {
            $sql = substr($sql, strlen($match[0]));
        }
        return $sql === '' ? '' : 'WHERE ' . $head . $sql . $tail;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function applySet(string $sql, string $dialect = 'portable'): string
    {
        [$head, $sql, $tail] = SqlBoundaries::fragmentEdges($sql, $dialect);
        $sql = trim($sql, ", \t\r\n\v\f");
        return $sql === '' ? '' : 'SET ' . $head . $sql . $tail;
    }

    /**
     * @param string[] $prefixOverrides
     * @param string[] $suffixOverrides
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function applyTrim(
        string $sql,
        ?string $prefix,
        ?string $suffix,
        array $prefixOverrides,
        array $suffixOverrides,
        string $dialect = 'portable',
    ): string {
        [$head, $sql, $tail] = SqlBoundaries::fragmentEdges($sql, $dialect);
        if ($sql === '') {
            return '';
        }
        foreach ($prefixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $boundary = preg_match('/\w$/', $token) ? '(?![\w$])' : '';
            $pattern = '/^' . preg_quote($token, '/') . $boundary . '/i';
            if (preg_match($pattern, $sql) === 1) {
                $sql = ltrim(substr($sql, strlen($token)));
                break;
            }
        }
        foreach ($suffixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $boundary = preg_match('/^\w/', $token) ? '(?<![\w$.:])' : '';
            $pattern = '/' . $boundary . preg_quote($token, '/') . '$/i';
            if (preg_match($pattern, $sql) === 1) {
                $sql = rtrim(substr($sql, 0, -strlen($token)));
                break;
            }
        }
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
        $sql = $head . $sql . $tail;
        if ($prefix !== null && $prefix !== '') {
            $sql = $prefix . ' ' . $sql;
        }
        if ($suffix !== null && $suffix !== '') {
            $sql = $sql . ' ' . $suffix;
        }
        return trim($sql);
    }

    /**
     * @param array<string, string> $map
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function replaceParamKeys(string $sql, array $map, string $dialect = 'portable'): string
    {
        if ($sql === '' || $map === []) {
            return $sql;
        }

        $out = '';
        $start = 0;
        foreach (SqlLexer::scan($sql, 'paths', $dialect) as $offset => $name) {
            $end = $offset + 1 + strlen($name);
            if (isset($map[$name])) {
                $out .= substr($sql, $start, $offset - $start) . ':' . $map[$name];
                $start = $end;
            }
        }

        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /**
     * Give a nested query its own set of placeholders. Rewrite all names in one
     * pass so generated names cannot be mistaken for another source key.
     * @internal
     * @param array<string, mixed> $bind
     */
    public static function embedQuery(BindableQuery $query, string $prefix, array &$bind): string
    {
        $sql = (string)$query;
        $keys = [];
        foreach ($query->getBindParams() as $key => $value) {
            $name = ltrim($key, ':');
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name)) {
                throw new \InvalidArgumentException("Invalid subquery parameter '{$key}'");
            }
            $target = $prefix . $name;
            if (array_key_exists($target, $bind)) {
                throw new \RuntimeException("Subquery parameter '{$target}' is already bound");
            }
            $keys[$name] = $target;
            $bind[$target] = $value;
        }
        return SqlBoundaries::beforeClause(self::replaceParamKeys($sql, $keys), '');
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $bind
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function replaceTextParams(
        string $sql,
        array $params,
        string $mode,
        ?array &$bind = null,
        string $site = '0',
        string $dialect = 'portable',
    ): string {
        if ($params === []) {
            return $sql;
        }

        $replacements = [];
        $nested = [];
        $index = 0;
        foreach ($params as $name => $value) {
            $replacements['${' . $name . '}'] = self::formatTextParam($value, $mode, $site, $index, $nested);
        }
        $sql = self::mapSqlCode($sql, static fn(string $part): string => strtr($part, $replacements), $dialect);
        if ($nested !== []) {
            if ($bind === null) {
                throw new \InvalidArgumentException('A bind array is required for a parameterized subquery');
            }
            if (array_intersect_key($bind, $nested) !== []) {
                throw new \RuntimeException('Subquery binding collides with an existing parameter');
            }
            $bind += $nested;
        }
        return $sql;
    }

    /** @param array<string, mixed> $bindings */
    private static function formatTextParam(
        mixed $value,
        string $mode,
        string $site,
        int &$index,
        array &$bindings,
    ): string {
        if ($mode === 'none') {
            throw new \RuntimeException('Text substitution is disabled');
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::formatTextParam($item, $mode, $site, $index, $bindings);
            }
            return implode(', ', $parts);
        }
        if ($value instanceof BindableQuery && $mode === 'raw') {
            return self::embedQuery($value, "__text_{$site}_" . $index++ . '_', $bindings);
        }
        if (is_object($value)) {
            if (!method_exists($value, '__toString')) {
                throw new \RuntimeException('Text param must be scalar or stringable');
            }
            $value = (string)$value;
        } elseif (is_bool($value)) {
            $value = $value ? '1' : '0';
        } elseif ($value === null) {
            throw new \RuntimeException('Text param cannot be null');
        } else {
            $value = (string)$value;
        }

        if ($mode === 'identifier') {
            $value = trim($value);
            self::assertIdentifierList($value);
        } elseif ($mode !== 'raw') {
            throw new \RuntimeException("Unsupported text substitution mode: {$mode}");
        }
        return $value;
    }

    private static function assertIdentifierList(string $value): void
    {
        $len = strlen($value);
        if ($len > self::MAX_IDENTIFIER_TEXT_PARAM_LENGTH) {
            throw self::invalidIdentifierListException($value);
        }
        $pos = 0;
        self::skipIdentifierWhitespace($value, $pos, $len);
        if ($pos >= $len) {
            throw self::invalidIdentifierListException($value);
        }

        while (true) {
            self::parseIdentifierExpr($value, $pos, $len, 0);
            self::skipIdentifierWhitespace($value, $pos, $len);
            if ($pos >= $len) {
                return;
            }
            if ($value[$pos] === ',') {
                $pos++;
                self::skipIdentifierWhitespace($value, $pos, $len);
                if ($pos >= $len) {
                    throw self::invalidIdentifierListException($value);
                }
                continue;
            }
            throw self::invalidIdentifierListException($value);
        }
    }

    private static function parseIdentifierExpr(string $value, int &$pos, int $len, int $depth): void
    {
        self::parseSelectableExpr($value, $pos, $len, $depth);
        self::skipIdentifierWhitespace($value, $pos, $len);
        if (self::tryIdentifierKeyword($value, $pos, $len, 'AS')) {
            self::skipIdentifierWhitespace($value, $pos, $len);
            self::parseIdentifier($value, $pos, $len);
            return;
        }

        $hasOrder = false;
        if (self::tryIdentifierKeyword($value, $pos, $len, 'ASC')) {
            $hasOrder = true;
        } elseif (self::tryIdentifierKeyword($value, $pos, $len, 'DESC')) {
            $hasOrder = true;
        }
        self::skipIdentifierWhitespace($value, $pos, $len);
        if (self::tryIdentifierKeyword($value, $pos, $len, 'NULLS')) {
            self::skipIdentifierWhitespace($value, $pos, $len);
            if (
                !self::tryIdentifierKeyword($value, $pos, $len, 'FIRST')
                && !self::tryIdentifierKeyword($value, $pos, $len, 'LAST')
            ) {
                throw self::invalidIdentifierListException($value);
            }
        } elseif ($hasOrder) {
            return;
        }
    }

    private static function parseSelectableExpr(string $value, int &$pos, int $len, int $depth): void
    {
        if ($depth > self::MAX_IDENTIFIER_EXPR_DEPTH) {
            throw self::invalidIdentifierListException($value);
        }
        self::parseQualifiedName($value, $pos, $len);
        self::skipIdentifierWhitespace($value, $pos, $len);
        if ($pos < $len && $value[$pos] === '(') {
            $pos++;
            self::skipIdentifierWhitespace($value, $pos, $len);
            if ($pos < $len && $value[$pos] === ')') {
                $pos++;
                return;
            }
            while (true) {
                self::skipIdentifierWhitespace($value, $pos, $len);
                if ($pos >= $len) {
                    throw self::invalidIdentifierListException($value);
                }
                if ($value[$pos] === '*') {
                    $pos++;
                } elseif (self::isNumberStart($value[$pos])) {
                    self::parseNumberLiteral($value, $pos, $len);
                } else {
                    self::parseSelectableExpr($value, $pos, $len, $depth + 1);
                }
                self::skipIdentifierWhitespace($value, $pos, $len);
                if ($pos >= $len) {
                    throw self::invalidIdentifierListException($value);
                }
                if ($value[$pos] === ',') {
                    $pos++;
                    continue;
                }
                if ($value[$pos] === ')') {
                    $pos++;
                    break;
                }
                throw self::invalidIdentifierListException($value);
            }
        }
    }

    private static function parseQualifiedName(string $value, int &$pos, int $len): void
    {
        self::parseIdentifier($value, $pos, $len);
        while ($pos < $len && $value[$pos] === '.') {
            $pos++;
            self::parseIdentifier($value, $pos, $len);
        }
    }

    private static function parseIdentifier(string $value, int &$pos, int $len): void
    {
        if ($pos >= $len || !str_contains(SqlLexer::IDENTIFIER_START, $value[$pos])) {
            throw self::invalidIdentifierListException($value);
        }
        $pos += strspn($value, SqlLexer::IDENTIFIER_CHARS, $pos);
    }

    private static function parseNumberLiteral(string $value, int &$pos, int $len): void
    {
        if ($pos < $len && ($value[$pos] === '+' || $value[$pos] === '-')) {
            $pos++;
        }
        $digitsStart = $pos;
        while ($pos < $len && ctype_digit($value[$pos])) {
            $pos++;
        }
        $hasDigits = $pos > $digitsStart;
        if ($pos < $len && $value[$pos] === '.') {
            $pos++;
            $fractionStart = $pos;
            while ($pos < $len && ctype_digit($value[$pos])) {
                $pos++;
            }
            $hasDigits = $hasDigits || $pos > $fractionStart;
        }
        if (!$hasDigits) {
            throw self::invalidIdentifierListException($value);
        }
    }

    private static function invalidIdentifierListException(string $value): \RuntimeException
    {
        return new \RuntimeException(
            'Invalid identifier list for text substitution (len=' . strlen($value) . ')'
        );
    }

    private static function normalizeAllowlistContext(string $context): string
    {
        $context = trim($context);
        if ($context === '') {
            return 'identifier';
        }
        if (preg_match('/^[a-zA-Z0-9_.:-]{1,64}$/', $context) !== 1) {
            return 'identifier';
        }
        return $context;
    }

    /**
     * @param array<string|int, string|\Stringable> $allowlist
     * @return array<string, string>
     */
    private static function normalizeIdentifierAllowlist(array $allowlist, string $context): array
    {
        if ($allowlist === []) {
            throw new \RuntimeException("{$context} allowlist is empty");
        }

        $normalized = [];
        foreach ($allowlist as $key => $fragment) {
            $allowlistKey = trim((string)$key);
            if ($allowlistKey === '') {
                throw new \RuntimeException("{$context} allowlist contains empty key");
            }
            if (array_key_exists($allowlistKey, $normalized)) {
                throw new \RuntimeException("{$context} allowlist contains duplicate key '{$allowlistKey}'");
            }
            if (!self::isStringable($fragment)) {
                throw new \RuntimeException("{$context} allowlist fragment for key '{$allowlistKey}' must be stringable");
            }
            $normalized[$allowlistKey] = self::identifier($fragment);
        }

        return $normalized;
    }

    private static function isStringable(mixed $value): bool
    {
        return is_string($value) || $value instanceof \Stringable;
    }

    private static function normalizeAllowlistKey(string|\Stringable $key): string
    {
        if (is_object($key)) {
            $key = (string)$key;
        }
        return trim($key);
    }

    /**
     * @param array<string, string> $allowlist
     */
    private static function resolveIdentifierAllowlistKey(string $key, array $allowlist, string $context): string
    {
        if ($key === '' || !array_key_exists($key, $allowlist)) {
            throw new \RuntimeException("Unknown {$context} allowlist key (len=" . strlen($key) . ')');
        }
        return $allowlist[$key];
    }

    private static function skipIdentifierWhitespace(string $value, int &$pos, int $len): void
    {
        while ($pos < $len && ctype_space($value[$pos])) {
            $pos++;
        }
    }

    private static function tryIdentifierKeyword(string $value, int &$pos, int $len, string $keyword): bool
    {
        $kwLen = strlen($keyword);
        if ($pos + $kwLen > $len) {
            return false;
        }
        if (substr_compare($value, $keyword, $pos, $kwLen, true) !== 0) {
            return false;
        }
        $next = $pos + $kwLen;
        if ($next < $len && str_contains(SqlLexer::IDENTIFIER_CHARS, $value[$next])) {
            return false;
        }
        $pos = $next;
        return true;
    }

    private static function isNumberStart(string $ch): bool
    {
        return ($ch >= '0' && $ch <= '9') || $ch === '+' || $ch === '-';
    }
}
