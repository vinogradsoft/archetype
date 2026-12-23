<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @internal One profile per SQL syntax. SqlScan selects the output independently. */
final readonly class SqlLexicalRules
{
    public const array MODES = ['standard', 'mysql', 'sqlite'];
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
    ) {}

    /** @param 'portable'|'standard'|'mysql'|'sqlite' $mode */
    public static function forMode(string $mode): self
    {
        static $profiles = [
            'portable' => new self(),
            'standard' => new self(dashWithoutSpace: true, nestedComments: true),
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

    public static function variesOnMySql(string $sql): bool
    {
        return str_contains($sql, '--') || str_contains($sql, '#') || self::hasBackslashQuotes($sql)
            || self::mayHaveExecutableComment($sql)
            || (str_contains($sql, '$') && preg_match('/\$(?:[a-zA-Z_]\w*)?\$/', $sql) === 1);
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
        return str_contains($sql, '[');
    }

    /** Only scans for unbound inputs need to distinguish these prefixes. */
    public static function mayHaveSqliteParameters(string $sql): bool
    {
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
