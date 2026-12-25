<?php
declare(strict_types=1);

namespace Archetype\Sql;

final class SqlIdentifiers
{
    private const int MAX_IDENTIFIER_TEXT_PARAM_LENGTH = 8192;

    /** @internal SQL values with the lexical shape of an unquoted name. */
    public const array BARE_VALUES = [
        'NULL' => true, 'TRUE' => true, 'FALSE' => true, 'UNKNOWN' => true,
        'CURRENT_DATE' => true, 'CURRENT_TIME' => true, 'CURRENT_TIMESTAMP' => true,
        'LOCALTIME' => true, 'LOCALTIMESTAMP' => true, 'UTC_DATE' => true, 'UTC_TIME' => true, 'UTC_TIMESTAMP' => true,
        'USER' => true, 'CURRENT_USER' => true, 'SESSION_USER' => true, 'SYSTEM_USER' => true,
        'CURRENT_ROLE' => true, 'CURRENT_CATALOG' => true, 'CURRENT_SCHEMA' => true,
    ];

    private const array RESERVED = SqlKeywords::OPERAND_PREFIXES + SqlKeywords::CLAUSES
        + SqlKeywords::PHRASE_STARTS + SqlKeywords::WINDOW_WORDS + [
            'ILIKE' => true, 'EXISTS' => true, 'REGEXP' => true, 'RLIKE' => true, 'ISNULL' => true,
            'NOTNULL' => true, 'GLOB' => true, 'MATCH' => true, 'DIV' => true, 'MOD' => true,
            'ANY' => true, 'SOME' => true, 'ALL' => true, 'END' => true, 'ASC' => true, 'DESC' => true,
            'NULLS' => true, 'FIRST' => true, 'LAST' => true, 'OFFSET' => true, 'WITH' => true,
            'VALUES' => true, 'DEFAULT' => true, 'TABLE' => true,
        ];
    private const array UNQUALIFIED = self::BARE_VALUES + SqlKeywords::TARGET_MODIFIERS;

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

    /** One unquoted name, optionally qualified. */
    public static function identifier(string|\Stringable $value): string
    {
        $name = trim((string)$value, " \t\r\n");
        if (strlen($name) > self::MAX_IDENTIFIER_TEXT_PARAM_LENGTH) {
            throw self::invalidIdentifierListException($name);
        }
        foreach (explode('.', $name) as $i => $part) {
            self::assertName($part, qualified: $i !== 0);
        }
        return $name;
    }

    /** @internal Validate the complete word spanning this boundary and return its end offset. */
    public static function joinedNameEnd(string $sql, int $offset): int
    {
        if ($offset === 0 || !isset($sql[$offset]) || !str_contains(SqlLexer::IDENTIFIER_CHARS, $sql[$offset - 1])
            || !str_contains(SqlLexer::IDENTIFIER_CHARS, $sql[$offset])) {
            return $offset;
        }
        $start = $offset - 1;
        while ($start > 0 && str_contains(SqlLexer::IDENTIFIER_CHARS, $sql[$start - 1])) {
            --$start;
        }
        $end = $offset + strspn($sql, SqlLexer::IDENTIFIER_CHARS, $offset);
        self::assertName(substr($sql, $start, $end - $start), qualified: $start > 0 && $sql[$start - 1] === '.');
        return $end;
    }

    /** @param string|\Stringable|array<array-key, string|\Stringable> $value */
    public static function identifierList(string|\Stringable|array $value): string
    {
        return self::formatList($value, aliases: false, ordering: false);
    }

    /** @param string|\Stringable|array<array-key, string|\Stringable> $value */
    public static function orderBy(string|\Stringable|array $value): string
    {
        return self::formatList($value, aliases: false, ordering: true);
    }

    /** @param string|\Stringable|array<array-key, string|\Stringable> $value */
    public static function selectList(string|\Stringable|array $value): string
    {
        return self::formatList($value, aliases: true, ordering: false);
    }

    /** @internal A text placeholder may carry one list of names, projections or sort keys. */
    public static function textList(mixed $value): string
    {
        return self::formatList($value, aliases: true, ordering: true);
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

        return self::textList($parts);
    }

    private static function formatList(mixed $value, bool $aliases, bool $ordering): string
    {
        $list = '';
        foreach (is_array($value) ? $value : [$value] as $item) {
            if (!self::isStringable($item)) {
                throw self::invalidIdentifierListException($list);
            }
            $part = trim((string)$item, " \t\r\n");
            if ($part === '' || strlen($list) + strlen($part) + ($list === '' ? 0 : 2) > self::MAX_IDENTIFIER_TEXT_PARAM_LENGTH) {
                throw self::invalidIdentifierListException($part);
            }
            $list .= ($list === '' ? '' : ', ') . $part;
        }

        foreach (explode(',', $list) as $field) {
            $tokens = preg_split('/[ \t\r\n]+/', trim($field, " \t\r\n"));
            if ($tokens === false) {
                throw self::invalidIdentifierListException($list);
            }
            self::identifier($tokens[0]);
            if (count($tokens) === 1) {
                continue;
            }
            if ($aliases && count($tokens) === 3 && strcasecmp($tokens[1], 'AS') === 0) {
                self::assertName($tokens[2]);
                $ordering = false;
                continue;
            }
            $suffix = strtoupper(implode(' ', array_slice($tokens, 1)));
            if (!$ordering || !in_array($suffix, [
                'ASC', 'DESC', 'NULLS FIRST', 'NULLS LAST',
                'ASC NULLS FIRST', 'ASC NULLS LAST', 'DESC NULLS FIRST', 'DESC NULLS LAST',
            ], true)) {
                throw self::invalidIdentifierListException($list);
            }
            $aliases = false;
        }
        return $list;
    }

    private static function assertName(string $name, bool $qualified = false): void
    {
        $upper = strtoupper($name);
        if ($name === '' || strlen($name) > self::MAX_IDENTIFIER_TEXT_PARAM_LENGTH
            || !str_contains(SqlLexer::IDENTIFIER_START, $name[0])
            || strspn($name, SqlLexer::IDENTIFIER_CHARS) !== strlen($name)
        ) {
            throw self::invalidIdentifierListException($name);
        }
        if (isset(self::RESERVED[$upper]) || (!$qualified && isset(self::UNQUALIFIED[$upper]))) {
            throw new \RuntimeException(
                "Invalid identifier list for text substitution (reserved word {$upper}). Choose another name or use fixed SQL"
            );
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
            $normalized[$allowlistKey] = self::textList($fragment);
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
}
