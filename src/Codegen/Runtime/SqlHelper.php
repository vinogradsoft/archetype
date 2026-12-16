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
    private const string PROJECTION = '/*projection*/';
    private const string GROUP_BY = '/*groupBy*/';
    private const string IDENTIFIER_START = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ_';
    private const string IDENTIFIER_CHARS = self::IDENTIFIER_START . '0123456789';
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
        foreach (self::scanSql($sql, 'parameters', 'mysql') as $offset => $name) {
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
     * Parse portable comments before collecting mapper parameters. Only the SQL
     * emitter can specialize the remaining operators for the selected provider.
     * @param 'portable'|'standard'|'mysql' $dialect
     */
    public static function stripLineComments(string $sql, string $dialect = 'portable'): string
    {
        if (!str_contains($sql, '--') && ($dialect !== 'mysql' || !str_contains($sql, '#'))) {
            return $sql;
        }
        $out = '';
        $start = 0;
        foreach (self::scanSql($sql, 'comments', $dialect) as $offset => $comment) {
            $out .= substr($sql, $start, $offset - $start) . ' ';
            $start = $offset + strlen($comment);
        }
        return $start === 0 ? $sql : $out . substr($sql, $start);
    }

    /**
     * Apply a transformation only between quoted literals, identifiers and comments.
     * @internal
     * @param callable(string):string $transform
     */
    public static function mapSqlCode(string $sql, callable $transform): string
    {
        if (strpbrk($sql, "'\"`/$-") === false) {
            return $transform($sql);
        }
        $out = '';
        $pos = 0;
        foreach (self::scanSql($sql, 'spans') as $offset => $span) {
            if ($pos < $offset) {
                $out .= $transform(substr($sql, $pos, $offset - $pos));
            }
            $out .= $span;
            $pos = $offset + strlen($span);
        }
        return $pos === strlen($sql) ? $out : $out . $transform(substr($sql, $pos));
    }

    /**
     * @param 'parameters'|'comments'|'tokens'|'columns'|'spans' $mode
     * @param 'portable'|'standard'|'mysql' $dialect
     * @return \Generator<int, string> Byte offset => name, comment, top-level token or protected span.
     */
    private static function scanSql(string $sql, string $mode, string $dialect = 'portable'): \Generator
    {
        $len = strlen($sql);
        $depth = 0;
        $skip = match ($mode) {
            'spans', 'comments' => "'\"`/$-#",
            'parameters' => "'\"`/$-#:",
            default => null,
        };
        for ($i = 0; $i < $len; $i++) {
            if ($skip !== null) {
                $i += strcspn($sql, $skip, $i);
                if ($i === $len) {
                    break;
                }
            }
            $ch = $sql[$i];

            // PostgreSQL uses # for XOR. MySQL parses --2 as arithmetic.
            $dashComment = $ch === '-' && ($sql[$i + 1] ?? '') === '-'
                && ($dialect === 'standard' || !isset($sql[$i + 2]) || ctype_space($sql[$i + 2]));
            if ($dashComment || ($ch === '#' && $dialect === 'mysql')) {
                $size = strcspn($sql, "\r\n", $i);
                if ($mode === 'comments' || $mode === 'spans') {
                    yield $i => substr($sql, $i, $size);
                }
                $i += $size - 1;
                continue;
            }

            $start = $i;
            if ($ch === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len - 1 : $end + 1;
            } elseif ($mode === 'columns' && $ch === '[') {
                $end = strpos($sql, ']', $i + 1);
                $i = $end === false ? $len - 1 : $end;
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                // Backticks escape only by doubling. Other quotes also accept a backslash.
                $stops = $ch === '`' ? $ch : $ch . '\\';
                $i++;
                while ($i < $len) {
                    $i += strcspn($sql, $stops, $i);
                    if ($i === $len) {
                        break;
                    }
                    if ($sql[$i] === $ch && ($sql[$i + 1] ?? '') !== $ch) {
                        break;
                    }
                    $i += 2;
                }
            } elseif ($ch === '$' && ($delimiter = self::readDollarQuoteDelimiter($sql, $i)) !== null) {
                $size = strlen($delimiter);
                $end = strpos($sql, $delimiter, $i + $size);
                $i = $end === false ? $len - 1 : $end + $size - 1;
            }
            if ($i !== $start) {
                if ($mode === 'spans') {
                    yield $start => substr($sql, $start, $i - $start + 1);
                } elseif ($mode === 'tokens' && $depth === 0 && $ch === '/') {
                    $marker = substr($sql, $start, $i - $start + 1);
                    if ($marker === self::PROJECTION || $marker === self::GROUP_BY) {
                        yield $start => $marker;
                    }
                } elseif ($mode === 'tokens' && $depth === 0 && ($ch === '"' || $ch === '`')) {
                    yield $start => '"'; // A quoted name occupies one token but never forms a keyword.
                } elseif ($mode === 'columns' && $ch !== '/' && $depth === 0) {
                    yield $start => strtoupper(substr($sql, $start + 1, $i - $start - 1));
                }
                continue;
            }

            if ($mode === 'tokens' || $mode === 'columns') {
                if ($ch === '(') {
                    if ($depth++ === 0) {
                        yield $i => '(';
                    }
                } elseif ($ch === ')') {
                    if ($depth > 0 && --$depth === 0) {
                        yield $i => ')';
                    }
                } elseif ($depth === 0 && $ch === ',' && $mode === 'tokens') {
                    yield $i => ',';
                } elseif ($depth === 0 && $ch === '|' && ($sql[$i + 1] ?? '') === '|') {
                    yield $i => '||';
                    $i++;
                } elseif ($depth === 0 && str_contains(self::IDENTIFIER_START, $ch)) {
                    $start = $i;
                    $i += strspn($sql, self::IDENTIFIER_CHARS, $i + 1);
                    if ($start === 0 || $sql[$start - 1] !== ':') {
                        yield $start => strtoupper(substr($sql, $start, $i - $start + 1));
                    }
                }
                continue;
            }
            if (
                $ch === ':'
                && $mode === 'parameters'
                && $i + 1 < $len
                && str_contains(self::IDENTIFIER_START, $sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = $i + 2 + strspn($sql, self::IDENTIFIER_CHARS, $i + 2);
                $name = substr($sql, $i + 1, $j - $i - 1);
                yield $i => $name;
                $i = $j - 1;
            }
        }
    }

    /** @return \Generator<int, string> Only complete, unquoted marker comments. */
    private static function projectionMarkers(string $sql): \Generator
    {
        foreach (self::scanSql($sql, 'spans') as $offset => $span) {
            if ($span === self::PROJECTION || $span === self::GROUP_BY) {
                yield $offset => $span;
            }
        }
    }

    /** @internal */
    public static function hasProjection(string $sql): bool
    {
        foreach (self::projectionMarkers($sql) as $marker) {
            if ($marker === self::PROJECTION) {
                return true;
            }
        }
        return false;
    }

    /**
     * @internal
     * @param list<string> $select
     * @param list<string> $group
     */
    public static function applyProjection(string $sql, array $select, array $group): string
    {
        $columns = implode(', ', $select);
        $groupBy = $group === [] ? '' : 'GROUP BY ' . implode(', ', $group);
        $projected = $grouped = false;
        $result = '';
        $start = 0;
        foreach (self::projectionMarkers($sql) as $offset => $marker) {
            $result .= substr($sql, $start, $offset - $start);
            $start = $offset + strlen($marker);
            // A comment can be the only separator between two SQL tokens.
            if ($offset > 0 && !ctype_space($sql[$offset - 1])) {
                $result .= ' ';
            }
            if ($marker === self::PROJECTION) {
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

    /** Collapse SQL whitespace without changing the contents of quoted spans. */
    public static function normalizeSql(string $sql): string
    {
        // An optional branch can leave just a comment, e.g. an omitted foreach item.
        if ((str_contains($sql, '/*') || str_contains($sql, '--')) && trim(self::codeMask($sql)) === '') {
            return '';
        }
        // Isolated ASCII spaces need no rewriting, even inside quotes.
        if (preg_match('/\s{2}|[^\S ]/', $sql) === 0) {
            return trim($sql);
        }
        // Leave dialect-specific line boundaries to the server. A collapsed newline can
        // turn a predicate into part of a PostgreSQL --comment or a MySQL # comment.
        if ((str_contains($sql, "\n") || str_contains($sql, "\r")) && self::mayContainLineComment($sql)) {
            return trim($sql);
        }

        return trim(self::mapSqlCode($sql, static fn(string $part): string =>
            preg_replace('/\s+/', ' ', $part)
                ?? throw new \RuntimeException('Cannot normalize SQL whitespace: ' . preg_last_error_msg())
        ));
    }

    private static function mayContainLineComment(string $sql): bool
    {
        return str_contains($sql, '--') || (str_contains($sql, '#') && preg_match('/#(?![{>-])/', $sql) === 1);
    }

    /** Expose SQL boundaries without interpreting punctuation inside quotes or comments. */
    private static function codeMask(string $sql): string
    {
        $code = '';
        $start = 0;
        foreach (self::scanSql($sql, 'spans') as $offset => $span) {
            // Preserve byte offsets. MySQL and MariaDB can execute versioned comments.
            $comment = $span[0] === '-' || ($span[0] === '/' && $span !== self::PROJECTION && $span !== self::GROUP_BY
                && !str_starts_with($span, '/*!') && !str_starts_with($span, '/*M!'));
            $code .= substr($sql, $start, $offset - $start) . str_repeat($comment ? ' ' : 'x', strlen($span));
            $start = $offset + strlen($span);
        }
        return $code . substr($sql, $start);
    }

    /** Keep trailing comments in the same statement as the clause being added. */
    private static function statementBody(string $sql): string
    {
        if (!str_contains($sql, ';')) {
            return rtrim($sql);
        }
        $code = self::codeMask($sql);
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

    private static function beforeClause(string $head, string $separator = ' '): string
    {
        return self::statementBody($head) . (self::mayContainLineComment($head) ? "\n" : $separator);
    }

    /** @internal Both lock clauses are compiled from the validated mapping. */
    public static function appendLock(
        Client $client,
        TransactionScope $scope,
        string $sql,
        string $context,
        string $lock,
        ?string $shareMode = null,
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
        $sql = self::statementBody($sql);
        if ($sql === '') {
            throw new \RuntimeException("Empty SQL for {$context}");
        }
        // A raw SQL fragment can end in a line comment, even after the mapper was compiled.
        return $sql . "\n" . $lock;
    }

    public static function appendWhereClause(string $sql, string $clause): string
    {
        $sql = trim($sql);
        $clause = trim($clause);
        if ($sql === '' || $clause === '') {
            return $sql;
        }

        $positions = self::clausePositions($sql);
        if ($positions['setOperator'] !== null) {
            throw new \RuntimeException(
                'Cannot append WHERE clause to top-level UNION/INTERSECT/EXCEPT query; apply filter in each branch'
            );
        }
        $cut = self::firstTopLevelPos([
            $positions['group'], $positions['having'], $positions['window'], $positions['order'],
            $positions['limit'],
            $positions['offset'], $positions['fetch'], $positions['lock'], $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $where = $positions['where'];
        $hasWhere = $where !== null && ($cut === null || $where < $cut);
        if ($hasWhere) {
            $head = self::groupDisjunction($head, $where + 5);
            $clause = self::groupDisjunction($clause);
        }
        return self::beforeClause($head) . ($hasWhere ? 'AND ' : 'WHERE ')
            . ($tail === '' ? $clause : self::beforeClause($clause) . ltrim($tail));
    }

    /**
     * @internal
     * @param string[] $conditions
     */
    public static function joinConditions(array $conditions): string
    {
        $group = count($conditions) > 1;
        $sql = '';
        foreach ($conditions as $condition) {
            if ($sql !== '') {
                $sql = self::beforeClause($sql) . 'AND ';
            }
            $sql .= $group ? self::groupDisjunction($condition) : $condition;
        }
        return self::beforeClause($sql, '');
    }

    /** AND binds more tightly than OR and MySQL XOR on either side of a new filter. */
    private static function groupDisjunction(string $sql, int $start = 0): string
    {
        if (preg_match('/\bX?OR\b|\|\|/i', $sql, offset: $start) !== 1) {
            return $sql;
        }
        $predicate = substr($sql, $start);
        foreach (self::scanSql($predicate, 'tokens') as $word) {
            if ($word === 'OR' || $word === 'XOR' || $word === '||') {
                $prefix = $start === 0 ? '' : substr($sql, 0, $start) . ' ';
                return $prefix . '(' . self::beforeClause(ltrim($predicate), '') . ')';
            }
        }

        return $sql;
    }

    /** @internal The keyset predicate and the outer sort must describe the same sequence. */
    public static function assertKeysetSource(string $sql): void
    {
        if (preg_match('/\b(?:ORDER|OFFSET|FETCH|LIMIT|UNION|INTERSECT|EXCEPT)\b/i', $sql) !== 1) {
            return;
        }
        $positions = self::clausePositions($sql);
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

    public static function hasTopLevelSetOperator(string $sql): bool
    {
        return self::clausePositions($sql)['setOperator'] !== null;
    }

    public static function hasTopLevelRowLock(string $sql): bool
    {
        return self::clausePositions($sql)['lock'] !== null;
    }

    /** @param 'portable'|'standard'|'mysql' $dialect */
    public static function hasTopLevelReturning(string $sql, string $dialect = 'portable'): bool
    {
        return stripos($sql, 'returning') !== false && self::clausePositions($sql, $dialect)['returning'] !== null;
    }

    public static function hasTopLevelConflict(string $sql): bool
    {
        return self::clausePositions($sql)['conflict'] !== null;
    }

    /** @internal ON CONFLICT DO UPDATE can change an existing row without inserting the attempted key. */
    public static function hasConflictUpdate(string $sql): bool
    {
        if (stripos($sql, 'conflict') === false || stripos($sql, 'update') === false) {
            return false;
        }
        $positions = self::clausePositions($sql, 'standard');
        return $positions['conflict'] !== null && $positions['set'] !== null && $positions['set'] > $positions['conflict'];
    }

    public static function appendReturningClause(string $sql, string $columns): string
    {
        return self::beforeClause($sql) . 'RETURNING ' . $columns;
    }

    /**
     * @param array<int, string|\Stringable> $orders
     */
    public static function appendOrderByClauses(string $sql, array $orders): string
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

        $positions = self::clausePositions($sql);
        $cut = self::firstTopLevelPos([
            $positions['limit'],
            $positions['offset'],
            $positions['fetch'],
            $positions['lock'],
            $positions['returning'],
        ]);
        $hasOrderBy = $positions['order'] !== null && ($cut === null || $positions['order'] < $cut);

        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);

        $prefix = $hasOrderBy ? self::beforeClause($head, '') . ', ' : self::beforeClause($head) . 'ORDER BY ';
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return $prefix . implode(', ', $normalized) . $tail;
    }

    public static function appendLimitClause(string $sql, int $limit): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $limit = max(0, $limit);

        $positions = self::clausePositions($sql);
        if ($positions['limit'] !== null || $positions['fetch'] !== null) {
            return $sql;
        }

        $cut = self::firstTopLevelPos([
            $positions['offset'],
            $positions['lock'],
            $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return self::beforeClause($head) . 'LIMIT ' . $limit . $tail;
    }

    public static function appendOffsetClause(string $sql, int $offset): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $offset = max(0, $offset);

        $positions = self::clausePositions($sql);
        if ($positions['offset'] !== null) {
            return $sql;
        }

        $cut = self::firstTopLevelPos([
            $positions['fetch'],
            $positions['lock'],
            $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        $limit = $positions['limit'] === null && $positions['fetch'] === null ? 'LIMIT ' . PHP_INT_MAX . ' ' : '';
        return self::beforeClause($head) . $limit . 'OFFSET ' . $offset . $tail;
    }

    public static function appendSetAssignment(string $sql, string $assignment): string
    {
        $sql = trim($sql);
        $assignment = trim($assignment);
        if ($sql === '' || $assignment === '') {
            return $sql;
        }

        $positions = self::clausePositions($sql);
        if ($positions['set'] === null) {
            return $sql;
        }
        $cut = self::firstTopLevelPos([
            $positions['from'], $positions['where'], $positions['group'], $positions['having'],
            $positions['order'], $positions['limit'], $positions['offset'], $positions['fetch'],
            $positions['lock'], $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : ' ' . substr($sql, $cut);
        $head = self::beforeClause($head, '');
        return $head . (str_ends_with($head, ',') ? ' ' : ', ') . $assignment . $tail;
    }

    /**
     * @internal
     * @param array<string, string> $values Policy column => SQL expression
     */
    public static function applyInsertPolicy(string $sql, array $values): string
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
        foreach (self::scanSql($sql, 'tokens') as $offset => $token) {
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
                    foreach (self::scanSql($columns, 'columns') as $name) {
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

    /** @return array{string, string, string} Leading trivia, expression, trailing trivia. */
    private static function fragmentEdges(string $sql): array
    {
        $sql = trim($sql);
        if (!str_contains($sql, '/*') && !str_contains($sql, '--')) {
            return ['', $sql, ''];
        }
        $code = self::codeMask($sql);
        $end = strlen(rtrim($code));
        if ($end === 0) {
            return ['', '', ''];
        }
        $start = strlen($code) - strlen(ltrim($code));
        return [substr($sql, 0, $start), substr($sql, $start, $end - $start), substr($sql, $end)];
    }

    public static function applyWhere(string $sql): string
    {
        [$head, $sql, $tail] = self::fragmentEdges($sql);
        while (preg_match('/^(?:AND|OR)(?![\w$])\s*/i', $sql, $match) === 1) {
            $sql = substr($sql, strlen($match[0]));
        }
        return $sql === '' ? '' : 'WHERE ' . $head . $sql . $tail;
    }

    public static function applySet(string $sql): string
    {
        [$head, $sql, $tail] = self::fragmentEdges($sql);
        $sql = trim($sql, ", \t\r\n\v\f");
        return $sql === '' ? '' : 'SET ' . $head . $sql . $tail;
    }

    /**
     * @param string[] $prefixOverrides
     * @param string[] $suffixOverrides
     */
    public static function applyTrim(
        string $sql,
        ?string $prefix,
        ?string $suffix,
        array $prefixOverrides,
        array $suffixOverrides
    ): string {
        [$head, $sql, $tail] = self::fragmentEdges($sql);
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
     */
    public static function replaceParamKeys(string $sql, array $map): string
    {
        if ($sql === '' || $map === []) {
            return $sql;
        }

        $out = '';
        $start = 0;
        foreach (self::scanSql($sql, 'parameters') as $offset => $name) {
            $end = $offset + 1 + strlen($name);
            if (($sql[$end] ?? '') === '.' && isset($sql[$end + 1]) && str_contains(self::IDENTIFIER_START, $sql[$end + 1])) {
                $property = $end + 1;
                $end = $property + strspn($sql, self::IDENTIFIER_CHARS, $property);
                $name .= '.' . substr($sql, $property, $end - $property);
            }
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
        return self::beforeClause(self::replaceParamKeys($sql, $keys), '');
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed>|null $bind
     */
    public static function replaceTextParams(
        string $sql,
        array $params,
        string $mode,
        ?array &$bind = null,
        string $site = '0',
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
        $sql = self::mapSqlCode($sql, static fn(string $part): string => strtr($part, $replacements));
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
        if ($pos >= $len || !str_contains(self::IDENTIFIER_START, $value[$pos])) {
            throw self::invalidIdentifierListException($value);
        }
        $pos += strspn($value, self::IDENTIFIER_CHARS, $pos);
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
        if ($next < $len && str_contains(self::IDENTIFIER_CHARS, $value[$next])) {
            return false;
        }
        $pos = $next;
        return true;
    }

    private static function isNumberStart(string $ch): bool
    {
        return ($ch >= '0' && $ch <= '9') || $ch === '+' || $ch === '-';
    }

    /**
     * @param 'portable'|'standard'|'mysql' $dialect
     * @return array{set:?int,from:?int,where:?int,group:?int,having:?int,window:?int,order:?int,limit:?int,offset:?int,
     *     fetch:?int,lock:?int,returning:?int,conflict:?int,setOperator:?int}
     */
    private static function clausePositions(string $sql, string $dialect = 'portable'): array
    {
        $positions = [
            'set' => null, 'from' => null, 'where' => null, 'group' => null, 'having' => null,
            'window' => null, 'order' => null,
            'limit' => null, 'offset' => null, 'fetch' => null, 'lock' => null,
            'returning' => null, 'conflict' => null, 'setOperator' => null,
        ];
        $pending = null;
        $start = 0;
        $update = false;
        $distinct = false;
        $projection = false;
        $window = $windowName = $windowAs = null;
        foreach (self::scanSql($sql, 'tokens', $dialect) as $offset => $word) {
            // Static tenant filters and dynamic policies can run before projection expansion.
            if ($word === self::PROJECTION) {
                $projection = true;
            } elseif ($word === self::GROUP_BY && $projection) {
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
            } elseif (in_array($word, ['UNION', 'INTERSECT', 'EXCEPT'], true)) {
                $positions['setOperator'] ??= $offset;
            } elseif ($word === ',' && $positions['limit'] !== null && $positions['returning'] === null && $positions['lock'] === null) {
                // MySQL and SQLite LIMIT offset, count specifies both bounds.
                $positions['offset'] ??= $offset;
            } elseif (in_array($word, ['WHERE', 'HAVING', 'LIMIT', 'OFFSET', 'RETURNING'], true)) {
                $positions[strtolower($word)] ??= $offset;
            }
            $distinct = $word === 'DISTINCT';
        }
        return $positions;
    }

    /**
     * @param array<int, ?int> $positions
     */
    private static function firstTopLevelPos(array $positions): ?int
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

    private static function readDollarQuoteDelimiter(string $sql, int $offset): ?string
    {
        if (($sql[$offset] ?? '') !== '$') {
            return null;
        }

        $end = strpos($sql, '$', $offset + 1);
        if ($end === false) {
            return null;
        }

        $tag = substr($sql, $offset + 1, $end - ($offset + 1));
        if ($tag === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tag) === 1) {
            return substr($sql, $offset, ($end - $offset) + 1);
        }

        return null;
    }
}
