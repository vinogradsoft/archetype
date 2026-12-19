<?php
declare(strict_types=1);

namespace Archetype\Codegen\Runtime;

/** @internal Select the view of the same SQL source that a consumer needs. */
enum SqlScan
{
    case Tokens;
    case Spans;
    case Fragments;
    case Comments;
    case Columns;
    case Parameters;
    case Paths;
    case Dml;

    public function skipCharacters(bool $brackets): ?string
    {
        return match ($this) {
            self::Spans, self::Comments, self::Fragments => $brackets ? "'\"`/$-#[" : "'\"`/$-#",
            self::Parameters, self::Paths => $brackets ? "'\"`/$-#:[" : "'\"`/$-#:",
            default => null,
        };
    }
}
