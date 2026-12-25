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
    /** Driver parameters in complete SQL supplied at execution time. Reject ambiguous markers or spans. */
    case RawParameters;
    /** Nested blocks, continued escape strings and bare CR comment endings for PDO_PGSQL. */
    case PostgresPrepare;
    case TextParameters;
    case Paths;
    case Dml;

    public const string QUOTE_OR_BLOCK = "'\"`/$";
    private const string SPAN_START = self::QUOTE_OR_BLOCK . '-#';
    public const string DRIVER_START = self::SPAN_START . ':@[]?';

    public static function nestedCharacters(bool $brackets): string
    {
        return $brackets ? self::SPAN_START . '[()' : self::SPAN_START . '()';
    }

    public function skipCharacters(bool $brackets): ?string
    {
        return match ($this) {
            self::Spans, self::Comments, self::Fragments, self::Statement, self::TextParameters, self::PostgresPrepare =>
                $brackets ? self::SPAN_START . '[' : self::SPAN_START,
            self::MapperParameters, self::RawParameters => self::DRIVER_START,
            self::Parameters, self::Paths => $brackets ? self::SPAN_START . ':[' : self::SPAN_START . ':',
            default => null,
        };
    }
}
