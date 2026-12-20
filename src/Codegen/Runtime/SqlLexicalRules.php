<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

/** @internal One profile per SQL syntax. SqlScan selects the output independently. */
final readonly class SqlLexicalRules
{
    public const array MODES = ['standard', 'mysql', 'sqlite'];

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
            || (str_contains($sql, '$') && preg_match('/\$(?:[a-zA-Z_]\w*)?\$/', $sql) === 1);
    }

    public static function variesOnSqlite(string $sql): bool
    {
        return str_contains($sql, '[');
    }

    /** Quotes or a block may extend past a line comment in only one variant. */
    public static function hasVariableSpans(string $sql): bool
    {
        return self::variesOnSqlite($sql) || self::hasBackslashQuotes($sql)
            || ((str_contains($sql, '--') || str_contains($sql, '#'))
                && (strpbrk($sql, "\r\n") !== false || str_contains($sql, '/*'))
                && preg_match('/--\S|#(?!\{)/', $sql) === 1 && strpbrk($sql, "'\"`/$") !== false);
    }
}
