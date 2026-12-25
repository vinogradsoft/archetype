<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @internal One profile per SQL syntax. SqlScan selects the output independently. */
final readonly class SqlLexicalRules
{
    public const array MODES = ['standard', 'mysql', 'sqlite'];
    // Before a literal $ (a non-word byte), \B rules out a preceding ASCII word byte.
    // PostgreSQL identifiers also admit $ and high bytes. Keep byte offsets intact.
    private const string DOLLAR_START = '\B(?<![$\x80-\xff])\$';
    private const string DOLLAR_DELIMITER = self::DOLLAR_START . '(?:[a-zA-Z_\x80-\xff][a-zA-Z_0-9\x80-\xff]*)?\$';
    private const string MYSQL_EXECUTABLE = '/*!';
    private const string MARIADB_EXECUTABLE = '/*M!';

    // An opening parenthesis can extend a binding on SQLite, but is safe before one.
    public const string AFTER_PARAMETER = " \t\r\n),=<>+-*/%";
    public const string BEFORE_PARAMETER = self::AFTER_PARAMETER . '(';

    private function __construct(
        public bool $dashWithoutSpace = false,
        public bool $hashComments = false,
        public bool $nestedComments = false,
        public bool $brackets = false,
        public bool $backslashQuotes = false,
        public bool $escapeStrings = true,
        public bool $dollarQuotes = false,
    ) {}

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    public static function forMode(string $mode): self
    {
        static $profiles = [
            // Preserve possible literal contents in partial templates. Composition checks complete SQL separately.
            'portable' => new self(dollarQuotes: true),
            'standard' => new self(dashWithoutSpace: true, nestedComments: true, dollarQuotes: true),
            'mysql' => new self(hashComments: true, backslashQuotes: true),
            'sqlite' => new self(dashWithoutSpace: true, brackets: true, escapeStrings: false),
        ];
        return $profiles[$mode];
    }

    // Cheap candidate checks only. The lexer decides which delimiters are SQL.
    public static function mayNest(string $sql): bool
    {
        $open = strpos($sql, '/*');
        return $open !== false && strpos($sql, '/*', $open + 2) !== false;
    }

    public static function hasBackslashQuotes(string $sql): bool
    {
        return str_contains($sql, "\\'") || str_contains($sql, '\\"');
    }

    /** PostgreSQL continues a string across whitespace containing a newline, including -- comments. */
    public static function continuedQuote(string $sql, int $after): ?int
    {
        $at = $after;
        $newline = false;
        while (true) {
            $at += strspn($sql, " \t\f", $at);
            if (($sql[$at] ?? '') === '-' && ($sql[$at + 1] ?? '') === '-') {
                $at += strcspn($sql, "\r\n", $at);
            }
            $byte = $sql[$at] ?? '';
            if ($byte !== "\n" && $byte !== "\r") {
                return $newline && $byte === "'" ? $at : null;
            }
            $newline = true;
            ++$at;
        }
    }

    public static function variesOnMySql(string $sql): bool
    {
        return str_contains($sql, '--') || str_contains($sql, '#') || self::hasBackslashQuotes($sql)
            || self::mayHaveExecutableComment($sql)
            || self::mayHaveDollarQuote($sql);
    }

    public static function mayHaveDollarQuote(string $sql): bool
    {
        return str_contains($sql, '$') && preg_match('/' . self::DOLLAR_DELIMITER . '/', $sql) === 1;
    }

    public static function mayHaveDollarNumber(string $sql): bool
    {
        return preg_match('/' . self::DOLLAR_START . '[0-9]/', $sql) === 1;
    }

    public static function mayHaveSqliteColonName(string $sql): bool
    {
        return str_contains($sql, ':::');
    }

    public static function dollarDelimiter(string $sql, int $offset): ?string
    {
        return preg_match('/\G' . self::DOLLAR_DELIMITER . '/', $sql, $match, offset: $offset) === 1 ? $match[0] : null;
    }

    public static function mayHaveExecutableComment(string $sql): bool
    {
        return str_contains($sql, self::MYSQL_EXECUTABLE) || str_contains($sql, self::MARIADB_EXECUTABLE);
    }

    public static function isExecutableComment(string $span): bool
    {
        return str_starts_with($span, self::MYSQL_EXECUTABLE) || str_starts_with($span, self::MARIADB_EXECUTABLE);
    }

    public static function variesOnSqlite(string $sql): bool
    {
        return str_contains($sql, '[') || self::mayHaveDollarQuote($sql);
    }

    /**
     * Candidates beyond PDO's ? and :name. Portable SQL must also cover SQLite,
     * whose prefixes include every possible PostgreSQL dollar slot.
     * @param 'standard'|'mysql'|'sqlite'|'portable' $mode
     */
    public static function mayHaveParameterPrefix(string $sql, string $mode): bool
    {
        if ($mode === 'standard') {
            return str_contains($sql, '$') && self::mayHaveDollarNumber($sql);
        }
        if ($mode === 'mysql') {
            return false;
        }
        return str_contains($sql, '@') || str_contains($sql, '$')
            || (str_contains($sql, '#') && preg_match('/#[^{]/', $sql) === 1);
    }

    /**
     * One scan suffices when the allowed lexers agree on quotes and comments.
     * @param non-empty-list<'standard'|'mysql'|'sqlite'> $modes
     * @return non-empty-list<'standard'|'mysql'|'sqlite'>
     */
    public static function distinctModes(string $sql, array $modes): array
    {
        if (count($modes) === 1 || self::mayNest($sql) || self::hasBackslashQuotes($sql)
            || (in_array('sqlite', $modes, true) && self::variesOnSqlite($sql))
            || (in_array('mysql', $modes, true) && self::variesOnMySql($sql))) {
            return $modes;
        }
        return [$modes[0]];
    }

    /** Quotes or a block may extend past a line comment in only one variant. */
    public static function hasVariableSpans(string $sql): bool
    {
        return self::variesOnSqlite($sql) || self::hasBackslashQuotes($sql)
            || ((str_contains($sql, '--') || str_contains($sql, '#'))
                && (strpbrk($sql, "\r\n") !== false || str_contains($sql, '/*'))
                && strpbrk($sql, SqlScan::QUOTE_OR_BLOCK) !== false && preg_match('/--\S|#(?!\{)/', $sql) === 1);
    }
}
