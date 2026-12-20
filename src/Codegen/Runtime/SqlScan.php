<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

/** @internal Select the view of the same SQL source that a consumer needs. */
enum SqlScan
{
    case Tokens;
    case Spans;
    case Fragments;
    /** Complete SQL after mapper placeholders have been replaced. */
    case Statement;
    case Comments;
    case Columns;
    case Parameters;
    case Paths;
    case Dml;

    private const string SPAN_START = "'\"`/$-#";

    public static function nestedCharacters(bool $brackets): string
    {
        return $brackets ? self::SPAN_START . '[()' : self::SPAN_START . '()';
    }

    public function skipCharacters(bool $brackets): ?string
    {
        return match ($this) {
            self::Spans, self::Comments, self::Fragments, self::Statement => $brackets ? self::SPAN_START . '[' : self::SPAN_START,
            self::Parameters, self::Paths => $brackets ? self::SPAN_START . ':[' : self::SPAN_START . ':',
            default => null,
        };
    }
}
