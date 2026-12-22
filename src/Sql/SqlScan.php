<?php
declare(strict_types=1);

namespace Archetype\Sql;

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
    /** Driver parameters before the mapper replaces #{...}. */
    case MapperParameters;
    /** Driver parameters in SQL supplied at execution time. */
    case RawParameters;
    case TextParameters;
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
            self::Spans, self::Comments, self::Fragments, self::Statement, self::TextParameters =>
                $brackets ? self::SPAN_START . '[' : self::SPAN_START,
            self::MapperParameters, self::RawParameters => self::SPAN_START . ':@[]?',
            self::Parameters, self::Paths => $brackets ? self::SPAN_START . ':[' : self::SPAN_START . ':',
            default => null,
        };
    }
}
