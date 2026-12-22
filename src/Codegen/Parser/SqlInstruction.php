<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;

/** @internal Instructions allowed in SQL. Only choose accepts when and otherwise. */
enum SqlInstruction: string
{
    case If = 'if';
    case Choose = 'choose';
    case Where = 'where';
    case Set = 'set';
    case Trim = 'trim';
    case Foreach = 'foreach';
    case Bind = 'bind';

    /** An attribute contains ordinary SQL unless an opening tag occurs outside a protected span. */
    public static function hasMarkup(string $sql, ?SqlDialect $dialect): bool
    {
        if (!str_contains($sql, '<')) {
            return false;
        }
        // A comparison such as code<trim (label) is a SQL function call.
        static $pattern = '~<(?:' . implode('|', array_column(self::cases(), 'value')) . ')(?=[\s/>])(?!\s*\()~';
        $found = false;
        SqlFragments::mapSqlCode($sql, static function (string $part) use (&$found, $pattern): string {
            $found = $found || preg_match($pattern, $part) === 1;
            return $part;
        }, $dialect?->lexerMode() ?? 'portable');
        return $found;
    }
}
