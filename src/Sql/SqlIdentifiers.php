<?php
declare(strict_types=1);

namespace Archetype\Sql;

final class SqlIdentifiers
{
    private const int MAX_IDENTIFIER_TEXT_PARAM_LENGTH = 8192;
    private const int MAX_IDENTIFIER_EXPR_DEPTH = 32;

    /** @internal Strip the qualifier of an unquoted mapper column, e.g. tasks.org_id. */
    public static function unqualifiedColumn(string $column): string
    {
        $dot = strrpos($column, '.');
        return $dot === false ? $column : substr($column, $dot + 1);
    }

    /** @internal Decode one lexer token. A quoted dot is part of the name. */
    public static function unquoteName(string $name): string
    {
        $quote = $name[0] ?? '';
        return match ($quote) {
            '"', '`' => str_replace($quote . $quote, $quote, substr($name, 1, -1)),
            '[' => substr($name, 1, -1),
            default => $name,
        };
    }

    /** @internal Quote one name from schema metadata. A dot is part of the name. */
    public static function quoteName(string $driver, string $name): string
    {
        $quote = match ($driver) {
            'pgsql' => '"',
            'mysql' => '`',
            default => throw new \InvalidArgumentException("Unsupported schema SQL driver '{$driver}'."),
        };
        return $quote . str_replace($quote, $quote . $quote, $name) . $quote;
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
