<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

final class SqlHelper
{
    private const int MAX_IDENTIFIER_TEXT_PARAM_LENGTH = 8192;
    private const int MAX_IDENTIFIER_EXPR_DEPTH = 32;

    /**
     * Runtime capability guard. No-op for legacy/custom clients that do not expose capabilities.
     */
    public static function assertClientFeature(
        \Archetype\Database\Client $client,
        string $feature,
        string $context = ''
    ): void {
        if (!$client instanceof \Archetype\Database\ProviderCapabilitiesProvider) {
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
     * @param string|Stringable|array<int, string|Stringable> $value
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
     * @param string|Stringable|array<int, string|Stringable> $value
     */
    public static function orderBy(string|\Stringable|array $value): string
    {
        return self::identifierList($value);
    }

    /**
     * Alias for identifierList, useful for SELECT lists.
     * @param string|Stringable|array<int, string|Stringable> $value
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
            if (!is_string($key) && !(is_object($key) && method_exists($key, '__toString'))) {
                throw new \RuntimeException("{$context} allowlist key at index {$idx} must be stringable");
            }
            $resolvedKey = self::normalizeAllowlistKey((string)$key);
            $parts[] = self::resolveIdentifierAllowlistKey($resolvedKey, $resolvedAllowlist, $context);
        }

        return implode(', ', $parts);
    }

    /**
     * Duplicate named placeholders are not supported by some PDO drivers (notably MySQL with native prepares).
     * This helper rewrites repeated placeholders to unique names and mirrors bind values.
     *
     * @param array<string, mixed> $bindValues
     * @return array{sql:string, bind:array<string, mixed>}
     */
    public static function uniquifyNamedPlaceholders(string $sql, array $bindValues): array
    {
        if ($bindValues === [] || !self::isAssocArray($bindValues)) {
            return ['sql' => $sql, 'bind' => $bindValues];
        }

        $valueByName = [];
        $prefersColonKey = [];
        $knownNames = [];
        foreach ($bindValues as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $hasColon = $key[0] === ':';
            $name = $hasColon ? substr($key, 1) : $key;
            if ($name === '') {
                continue;
            }
            $valueByName[$name] = $value;
            if (!isset($prefersColonKey[$name])) {
                $prefersColonKey[$name] = $hasColon;
            }
            $knownNames[$name] = true;
        }
        if ($valueByName === []) {
            return ['sql' => $sql, 'bind' => $bindValues];
        }

        $len = strlen($sql);
        $out = '';
        $seen = [];
        $extra = [];
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                $out .= $ch;
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }

            if ($inBlockComment) {
                $out .= $ch;
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $out .= '/';
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                $out .= $ch;
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        if ($delimLen > 1) {
                            $out .= substr($sql, $i + 1, $delimLen - 1);
                        }
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $out .= "'";
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $out .= '"';
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                $out .= $ch;
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $out .= '`';
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $out .= '--';
                $i++;
                $inLineComment = true;
                continue;
            }
            if ($ch === '#') {
                $out .= $ch;
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $out .= '/*';
                $i++;
                $inBlockComment = true;
                continue;
            }

            if ($ch === "'") {
                $out .= $ch;
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $out .= $ch;
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $out .= $ch;
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $delim = self::readDollarQuoteDelimiter($sql, $i);
                if ($delim !== null) {
                    $out .= $delim;
                    $i += strlen($delim) - 1;
                    $dollarDelim = $delim;
                    continue;
                }
            }

            if (
                $ch === ':'
                && $i + 1 < $len
                && self::isPlaceholderStart($sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = $i + 2;
                while ($j < $len && self::isPlaceholderPart($sql[$j])) {
                    $j++;
                }
                $name = substr($sql, $i + 1, $j - $i - 1);
                if (!array_key_exists($name, $valueByName)) {
                    $out .= ':' . $name;
                    $i = $j - 1;
                    continue;
                }

                $count = ($seen[$name] ?? 0) + 1;
                $seen[$name] = $count;
                if ($count === 1) {
                    $out .= ':' . $name;
                    $i = $j - 1;
                    continue;
                }

                $suffix = $count;
                $newName = $name . '__dup' . $suffix;
                while (isset($knownNames[$newName])) {
                    $suffix++;
                    $newName = $name . '__dup' . $suffix;
                }
                $knownNames[$newName] = true;

                $bindKey = ($prefersColonKey[$name] ?? false) ? ':' . $newName : $newName;
                $extra[$bindKey] = $valueByName[$name];
                $out .= ':' . $newName;
                $i = $j - 1;
                continue;
            }

            $out .= $ch;
        }

        if ($extra === []) {
            return ['sql' => $sql, 'bind' => $bindValues];
        }

        return ['sql' => $out, 'bind' => array_merge($bindValues, $extra)];
    }
    public static function normalizeSql(string $sql): string
    {
        $out = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $lastWasSpace = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $out .= "'";
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $out .= '"';
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                $out .= $ch;
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $out .= '`';
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $out .= $ch;
                $lastWasSpace = false;
                continue;
            }

            if (ctype_space($ch)) {
                if (!$lastWasSpace) {
                    $out .= ' ';
                    $lastWasSpace = true;
                }
                continue;
            }

            $out .= $ch;
            $lastWasSpace = false;
        }

        return trim($out);
    }

    public static function appendLock(string $sql, string $lock): string
    {
        $sql = trim($sql);
        $lock = trim($lock);
        if ($sql === '' || $lock === '') {
            return $sql;
        }
        $sql = rtrim($sql, " \t\n\r\0\x0B;");
        if ($sql === '') {
            return '';
        }
        return $sql . ' ' . $lock;
    }

    public static function appendWhereClause(string $sql, string $clause): string
    {
        $sql = trim($sql);
        $clause = trim($clause);
        if ($sql === '' || $clause === '') {
            return $sql;
        }

        [$head, $tail, $hasWhere, $hasTopLevelSetOperator] = self::splitSqlSuffixAndDetectWhere($sql);
        if ($hasTopLevelSetOperator) {
            throw new \RuntimeException(
                'Cannot append WHERE clause to top-level UNION/INTERSECT/EXCEPT query; apply filter in each branch'
            );
        }
        $prefix = $hasWhere ? ' AND ' : ' WHERE ';
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return rtrim($head) . $prefix . $clause . $tail;
    }

    public static function hasTopLevelSetOperator(string $sql): bool
    {
        $sql = trim($sql);
        if ($sql === '') {
            return false;
        }
        [, , , $hasTopLevelSetOperator] = self::splitSqlSuffixAndDetectWhere($sql);
        return $hasTopLevelSetOperator;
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
            if (!is_string($order) && !(is_object($order) && method_exists($order, '__toString'))) {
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

        $positions = self::findTopLevelOrderLimitPositions($sql);
        $cut = self::firstTopLevelPos([
            $positions['limit'],
            $positions['offset'],
            $positions['fetch'],
            $positions['for'],
            $positions['returning'],
        ]);
        $hasOrderBy = $positions['order'] !== null && ($cut === null || $positions['order'] < $cut);

        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);

        $prefix = $hasOrderBy ? ', ' : ' ORDER BY ';
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return rtrim($head) . $prefix . implode(', ', $normalized) . $tail;
    }

    public static function appendLimitClause(string $sql, int $limit): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $limit = max(0, $limit);

        $positions = self::findTopLevelOrderLimitPositions($sql);
        if ($positions['limit'] !== null) {
            return $sql;
        }

        $cut = self::firstTopLevelPos([
            $positions['offset'],
            $positions['fetch'],
            $positions['for'],
            $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return rtrim($head) . ' LIMIT ' . $limit . $tail;
    }

    public static function appendOffsetClause(string $sql, int $offset): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return $sql;
        }
        $offset = max(0, $offset);

        $positions = self::findTopLevelOrderLimitPositions($sql);
        if ($positions['offset'] !== null) {
            return $sql;
        }

        $cut = self::firstTopLevelPos([
            $positions['fetch'],
            $positions['for'],
            $positions['returning'],
        ]);
        $head = $cut === null ? $sql : substr($sql, 0, $cut);
        $tail = $cut === null ? '' : substr($sql, $cut);
        $tail = $tail === '' ? '' : ' ' . ltrim($tail);

        return rtrim($head) . ' OFFSET ' . $offset . $tail;
    }

    public static function appendSetAssignment(string $sql, string $assignment): string
    {
        $sql = trim($sql);
        $assignment = trim($assignment);
        if ($sql === '' || $assignment === '') {
            return $sql;
        }

        ['set' => $setPos, 'suffix' => $suffixPos] = self::findTopLevelUpdateSetAndSuffixPos($sql);
        if ($setPos === null) {
            return $sql;
        }

        $head = $suffixPos === null ? $sql : substr($sql, 0, $suffixPos);
        $tail = $suffixPos === null ? '' : substr($sql, $suffixPos);

        $head = rtrim($head);
        if ($head === '') {
            return $sql;
        }
        if (preg_match('/,\s*$/', $head) === 1) {
            $head .= ' ' . $assignment;
        } else {
            $head .= ', ' . $assignment;
        }
        if ($tail === '') {
            return $head;
        }
        return $head . ' ' . ltrim($tail);
    }

    public static function appendInsertColumnValue(string $sql, string $column, string $valueExpr): string
    {
        $sql = trim($sql);
        $column = trim($column);
        $valueExpr = trim($valueExpr);
        if ($sql === '' || $column === '' || $valueExpr === '') {
            return $sql;
        }

        $insertPos = self::findTopLevelKeywordPos($sql, 'INSERT');
        if ($insertPos === null) {
            return $sql;
        }
        $intoPos = self::findTopLevelKeywordPos($sql, 'INTO', $insertPos + strlen('INSERT'));
        if ($intoPos === null) {
            return $sql;
        }

        $columnsOpen = self::findSqlCharPos($sql, '(', $intoPos + strlen('INTO'), true);
        if ($columnsOpen === null) {
            return $sql;
        }
        $columnsClose = self::findMatchingParen($sql, $columnsOpen);
        if ($columnsClose === null) {
            return $sql;
        }

        $valuesPos = self::findTopLevelKeywordPos($sql, 'VALUES', $columnsClose + 1);
        if ($valuesPos === null) {
            return $sql;
        }
        $valuesOpen = self::findSqlCharPos($sql, '(', $valuesPos + strlen('VALUES'), true);
        if ($valuesOpen === null) {
            return $sql;
        }
        $valuesClose = self::findMatchingParen($sql, $valuesOpen);
        if ($valuesClose === null) {
            return $sql;
        }

        $sql = substr($sql, 0, $columnsClose) . ', ' . $column . substr($sql, $columnsClose);
        $shift = strlen(', ' . $column);
        $valuesOpen += $shift;
        $valuesClose += $shift;
        return substr($sql, 0, $valuesClose) . ', ' . $valueExpr . substr($sql, $valuesClose);
    }

    public static function applyWhere(string $sql): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
        while (preg_match('/^(AND|OR)\\b\\s*/i', $sql, $m) === 1) {
            $sql = ltrim(substr($sql, strlen($m[0])));
        }
        if ($sql === '') {
            return '';
        }
        return 'WHERE ' . $sql;
    }

    public static function applySet(string $sql): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
        while (str_starts_with($sql, ',')) {
            $sql = ltrim(substr($sql, 1));
        }
        while (str_ends_with($sql, ',')) {
            $sql = rtrim(substr($sql, 0, -1));
        }
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
        return 'SET ' . $sql;
    }

    /**
     * @return array{0:string,1:string,2:bool,3:bool} [head, tail, hasTopLevelWhere, hasTopLevelSetOperator]
     */
    private static function splitSqlSuffixAndDetectWhere(string $sql): array
    {
        $len = strlen($sql);
        $depth = 0;

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null; // e.g. "$$" or "$tag$" (Postgres dollar-quoted string)

        $hasWhere = false;
        $hasTopLevelSetOperator = false;
        $cut = null;

        $pending = null;
        $pendingPos = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            // comments (outside strings)
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            // strings/quoted identifiers
            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                // Best-effort support for Postgres dollar-quoted strings ($$...$$ or $tag$...$tag$).
                $end = strpos($sql, '$', $i + 1);
                if ($end !== false) {
                    $tag = substr($sql, $i + 1, $end - ($i + 1));
                    if ($tag === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tag) === 1) {
                        $dollarDelim = substr($sql, $i, ($end - $i) + 1);
                        $i = $end;
                        continue;
                    }
                }
            }

            // parens depth (outside strings/comments)
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            if (!self::isIdentifierStart($ch)) {
                continue;
            }

            $start = $i;
            $i++;
            while ($i < $len && self::isIdentifierPart($sql[$i])) {
                $i++;
            }
            $token = strtoupper(substr($sql, $start, $i - $start));

            if ($pending !== null) {
                $matched = false;
                if (($pending === 'ORDER' || $pending === 'GROUP') && $token === 'BY') {
                    $matched = true;
                } elseif ($pending === 'FOR' && ($token === 'UPDATE' || $token === 'SHARE')) {
                    $matched = true;
                } elseif ($pending === 'FETCH' && $token === 'FIRST') {
                    $matched = true;
                }
                if ($matched) {
                    $cut = $pendingPos;
                    break;
                }
                $pending = null;
                $pendingPos = null;
            }

            if ($token === 'WHERE') {
                $hasWhere = true;
            } elseif ($token === 'UNION' || $token === 'INTERSECT' || $token === 'EXCEPT') {
                $hasTopLevelSetOperator = true;
            } elseif (
                $token === 'HAVING'
                || $token === 'LIMIT'
                || $token === 'OFFSET'
                || $token === 'RETURNING'
            ) {
                $cut = $start;
                break;
            } elseif ($token === 'ORDER' || $token === 'GROUP' || $token === 'FOR' || $token === 'FETCH') {
                $pending = $token;
                $pendingPos = $start;
            }

            // The for-loop will increment $i once more, so rewind to last char of token.
            $i--;
        }

        if ($cut === null) {
            return [$sql, '', $hasWhere, $hasTopLevelSetOperator];
        }
        return [substr($sql, 0, $cut), substr($sql, $cut), $hasWhere, $hasTopLevelSetOperator];
    }

    /**
     * @return array{set:?int,suffix:?int}
     */
    private static function findTopLevelUpdateSetAndSuffixPos(string $sql): array
    {
        $len = strlen($sql);
        $depth = 0;

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        $seenUpdate = false;
        $setPos = null;
        $suffixPos = null;
        $pending = null;
        $pendingPos = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $delim = self::readDollarQuoteDelimiter($sql, $i);
                if ($delim !== null) {
                    $dollarDelim = $delim;
                    $i += strlen($delim) - 1;
                    continue;
                }
            }

            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth !== 0 || !self::isIdentifierStart($ch)) {
                continue;
            }

            $start = $i;
            $i++;
            while ($i < $len && self::isPlaceholderPart($sql[$i])) {
                $i++;
            }
            $token = strtoupper(substr($sql, $start, $i - $start));

            if ($pending !== null) {
                $matched = false;
                if (($pending === 'ORDER' || $pending === 'GROUP') && $token === 'BY') {
                    $matched = true;
                } elseif ($pending === 'FETCH' && $token === 'FIRST') {
                    $matched = true;
                } elseif ($pending === 'FOR' && ($token === 'UPDATE' || $token === 'SHARE')) {
                    $matched = true;
                }
                if ($matched && $setPos !== null) {
                    $suffixPos = $pendingPos;
                    break;
                }
                $pending = null;
                $pendingPos = null;
            }

            if (!$seenUpdate) {
                if ($token === 'UPDATE') {
                    $seenUpdate = true;
                }
                $i--;
                continue;
            }

            if ($setPos === null) {
                if ($token === 'SET') {
                    $setPos = $start;
                }
                $i--;
                continue;
            }

            if (
                $token === 'WHERE'
                || $token === 'RETURNING'
                || $token === 'LIMIT'
                || $token === 'OFFSET'
                || $token === 'HAVING'
            ) {
                $suffixPos = $start;
                break;
            }

            if ($token === 'ORDER' || $token === 'GROUP' || $token === 'FETCH' || $token === 'FOR') {
                $pending = $token;
                $pendingPos = $start;
            }

            $i--;
        }

        return ['set' => $setPos, 'suffix' => $suffixPos];
    }

    private static function findTopLevelKeywordPos(string $sql, string $keyword, int $offset = 0): ?int
    {
        $keyword = strtoupper($keyword);
        $len = strlen($sql);
        $depth = 0;

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $delim = self::readDollarQuoteDelimiter($sql, $i);
                if ($delim !== null) {
                    $dollarDelim = $delim;
                    $i += strlen($delim) - 1;
                    continue;
                }
            }

            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth !== 0 || !self::isIdentifierStart($ch)) {
                continue;
            }

            $start = $i;
            $i++;
            while ($i < $len && self::isPlaceholderPart($sql[$i])) {
                $i++;
            }

            if ($start >= $offset && strtoupper(substr($sql, $start, $i - $start)) === $keyword) {
                return $start;
            }

            $i--;
        }

        return null;
    }

    private static function findSqlCharPos(
        string $sql,
        string $char,
        int $offset = 0,
        bool $topLevelOnly = false
    ): ?int {
        if ($char === '' || strlen($char) !== 1) {
            return null;
        }

        $len = strlen($sql);
        $depth = 0;

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $delim = self::readDollarQuoteDelimiter($sql, $i);
                if ($delim !== null) {
                    $dollarDelim = $delim;
                    $i += strlen($delim) - 1;
                    continue;
                }
            }

            if ($i >= $offset && $ch === $char && (!$topLevelOnly || $depth === 0)) {
                return $i;
            }

            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
            }
        }

        return null;
    }

    private static function findMatchingParen(string $sql, int $openPos): ?int
    {
        $len = strlen($sql);
        $depth = 0;
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        for ($i = $openPos; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }
            if ($dollarDelim !== null) {
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $delim = self::readDollarQuoteDelimiter($sql, $i);
                if ($delim !== null) {
                    $dollarDelim = $delim;
                    $i += strlen($delim) - 1;
                    continue;
                }
            }
            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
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
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
        foreach ($prefixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $pattern = '/^' . preg_quote($token, '/') . (preg_match('/^[A-Za-z0-9_]+$/', $token) ? '\\\\b' : '') . '\\\\s*/i';
            if (preg_match($pattern, $sql) === 1) {
                $sql = preg_replace($pattern, '', $sql, 1) ?? $sql;
                break;
            }
        }
        foreach ($suffixOverrides as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            $pattern = '/\\\\s*' . preg_quote($token, '/') . (preg_match('/^[A-Za-z0-9_]+$/', $token) ? '\\\\b' : '') . '$/i';
            if (preg_match($pattern, $sql) === 1) {
                $sql = preg_replace($pattern, '', $sql, 1) ?? $sql;
                break;
            }
        }
        $sql = trim($sql);
        if ($sql === '') {
            return '';
        }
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

        $len = strlen($sql);
        $out = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                $out .= $ch;
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }

            if ($inBlockComment) {
                $out .= $ch;
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $out .= '/';
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                $out .= $ch;
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        if ($delimLen > 1) {
                            $out .= substr($sql, $i + 1, $delimLen - 1);
                        }
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $out .= "'";
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }

            if ($inDouble) {
                $out .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $out .= $sql[$i + 1];
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $out .= '"';
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }

            if ($inBacktick) {
                $out .= $ch;
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $out .= '`';
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $out .= '--';
                $i++;
                $inLineComment = true;
                continue;
            }
            if ($ch === '#') {
                $out .= $ch;
                $inLineComment = true;
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $out .= '/*';
                $i++;
                $inBlockComment = true;
                continue;
            }

            if ($ch === "'") {
                $out .= $ch;
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $out .= $ch;
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $out .= $ch;
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $delim = self::readDollarQuoteDelimiter($sql, $i);
                if ($delim !== null) {
                    $out .= $delim;
                    $i += strlen($delim) - 1;
                    $dollarDelim = $delim;
                    continue;
                }
            }

            if (
                $ch === ':'
                && $i + 1 < $len
                && self::isPlaceholderStart($sql[$i + 1])
                && ($i === 0 || $sql[$i - 1] !== ':')
            ) {
                $j = $i + 2;
                while ($j < $len && self::isPlaceholderPart($sql[$j])) {
                    $j++;
                }
                $name = substr($sql, $i + 1, $j - $i - 1);

                if ($j < $len && $sql[$j] === '.' && $j + 1 < $len && self::isPlaceholderStart($sql[$j + 1])) {
                    $k = $j + 2;
                    while ($k < $len && self::isPlaceholderPart($sql[$k])) {
                        $k++;
                    }
                    $dotted = $name . '.' . substr($sql, $j + 1, $k - $j - 1);
                    if (array_key_exists($dotted, $map)) {
                        $out .= ':' . $map[$dotted];
                    } else {
                        $out .= ':' . $dotted;
                    }
                    $i = $k - 1;
                    continue;
                }

                if (array_key_exists($name, $map)) {
                    $out .= ':' . $map[$name];
                } else {
                    $out .= ':' . $name;
                }
                $i = $j - 1;
                continue;
            }

            $out .= $ch;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function replaceTextParams(string $sql, array $params, string $mode): string
    {
        if ($params === []) {
            return $sql;
        }
        foreach ($params as $name => $value) {
            $token = '${' . $name . '}';
            $sql = str_replace($token, self::formatTextParam($value, $mode), $sql);
        }
        return $sql;
    }

    /**
     * Extract bind parameters from BindableQuery instances in text params.
     *
     * @param array<string, mixed> $textParams
     * @return array<string, mixed>
     */
    public static function extractBindableQueryParams(array $textParams): array
    {
        $bind = [];
        foreach ($textParams as $value) {
            if ($value instanceof \Archetype\Query\BindableQuery) {
                foreach ($value->getBindParams() as $k => $v) {
                    $bind[$k] = $v;
                }
            }
        }
        return $bind;
    }

    private static function formatTextParam(mixed $value, string $mode): string
    {
        if ($mode === 'none') {
            throw new \RuntimeException('Text substitution is disabled');
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::formatTextParam($item, $mode);
            }
            return implode(', ', $parts);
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
        if ($pos >= $len || !self::isIdentifierStart($value[$pos])) {
            throw self::invalidIdentifierListException($value);
        }
        $pos++;
        while ($pos < $len && self::isIdentifierPart($value[$pos])) {
            $pos++;
        }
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
            if (!is_string($fragment) && !(is_object($fragment) && method_exists($fragment, '__toString'))) {
                throw new \RuntimeException("{$context} allowlist fragment for key '{$allowlistKey}' must be stringable");
            }
            $normalized[$allowlistKey] = self::identifier($fragment);
        }

        return $normalized;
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
        if ($next < $len && self::isIdentifierPart($value[$next])) {
            return false;
        }
        $pos = $next;
        return true;
    }

    private static function isIdentifierStart(string $ch): bool
    {
        return ($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z') || $ch === '_';
    }

    private static function isIdentifierPart(string $ch): bool
    {
        return self::isIdentifierStart($ch) || ($ch >= '0' && $ch <= '9');
    }

    private static function isNumberStart(string $ch): bool
    {
        return ($ch >= '0' && $ch <= '9') || $ch === '+' || $ch === '-';
    }

    /**
     * @return array{order:?int,limit:?int,offset:?int,fetch:?int,for:?int,returning:?int}
     */
    private static function findTopLevelOrderLimitPositions(string $sql): array
    {
        $positions = [
            'order' => null,
            'limit' => null,
            'offset' => null,
            'fetch' => null,
            'for' => null,
            'returning' => null,
        ];

        $len = strlen($sql);
        $depth = 0;

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;
        $dollarDelim = null;

        $pending = null;
        $pendingPos = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($ch === '*' && $i + 1 < $len && $sql[$i + 1] === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }

            if ($dollarDelim !== null) {
                if ($ch === '$') {
                    $delimLen = strlen($dollarDelim);
                    if ($delimLen > 0 && substr($sql, $i, $delimLen) === $dollarDelim) {
                        $i += $delimLen - 1;
                        $dollarDelim = null;
                    }
                }
                continue;
            }

            if ($inSingle) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inSingle = false;
                }
                continue;
            }
            if ($inDouble) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '"') {
                    if ($i + 1 < $len && $sql[$i + 1] === '"') {
                        $i++;
                        continue;
                    }
                    $inDouble = false;
                }
                continue;
            }
            if ($inBacktick) {
                if ($ch === '\\\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === '`') {
                    if ($i + 1 < $len && $sql[$i + 1] === '`') {
                        $i++;
                        continue;
                    }
                    $inBacktick = false;
                }
                continue;
            }

            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $next = $i + 2 < $len ? $sql[$i + 2] : '';
                if ($next === '' || ctype_space($next)) {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }

            if ($ch === "'") {
                $inSingle = true;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                continue;
            }
            if ($ch === '$') {
                $end = strpos($sql, '$', $i + 1);
                if ($end !== false) {
                    $tag = substr($sql, $i + 1, $end - ($i + 1));
                    if ($tag === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $tag) === 1) {
                        $dollarDelim = substr($sql, $i, ($end - $i) + 1);
                        $i = $end;
                        continue;
                    }
                }
            }

            if ($ch === '(') {
                $depth++;
                continue;
            }
            if ($ch === ')') {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($depth !== 0 || !self::isIdentifierStart($ch)) {
                continue;
            }

            $start = $i;
            $i++;
            while ($i < $len && self::isIdentifierPart($sql[$i])) {
                $i++;
            }
            $token = strtoupper(substr($sql, $start, $i - $start));

            if ($pending !== null) {
                $matched = false;
                if ($pending === 'ORDER' && $token === 'BY') {
                    if ($positions['order'] === null) {
                        $positions['order'] = $pendingPos;
                    }
                    $matched = true;
                } elseif ($pending === 'FOR' && ($token === 'UPDATE' || $token === 'SHARE')) {
                    if ($positions['for'] === null) {
                        $positions['for'] = $pendingPos;
                    }
                    $matched = true;
                } elseif ($pending === 'FETCH' && $token === 'FIRST') {
                    if ($positions['fetch'] === null) {
                        $positions['fetch'] = $pendingPos;
                    }
                    $matched = true;
                }
                $pending = null;
                $pendingPos = null;
                if ($matched) {
                    $i--;
                    continue;
                }
            }

            if ($token === 'LIMIT') {
                if ($positions['limit'] === null) {
                    $positions['limit'] = $start;
                }
            } elseif ($token === 'OFFSET') {
                if ($positions['offset'] === null) {
                    $positions['offset'] = $start;
                }
            } elseif ($token === 'RETURNING') {
                if ($positions['returning'] === null) {
                    $positions['returning'] = $start;
                }
            } elseif ($token === 'ORDER' || $token === 'FOR' || $token === 'FETCH') {
                $pending = $token;
                $pendingPos = $start;
            }

            $i--;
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

    private static function isAssocArray(array $value): bool
    {
        return array_keys($value) !== range(0, count($value) - 1);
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

    private static function isPlaceholderStart(string $char): bool
    {
        return ($char >= 'a' && $char <= 'z')
            || ($char >= 'A' && $char <= 'Z')
            || $char === '_';
    }

    private static function isPlaceholderPart(string $char): bool
    {
        return self::isPlaceholderStart($char) || ($char >= '0' && $char <= '9');
    }
}
