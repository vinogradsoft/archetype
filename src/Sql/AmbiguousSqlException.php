<?php
declare(strict_types=1);

namespace Archetype\Sql;

/** @internal The lexer could not determine a safe point for a required SQL change. */
final class AmbiguousSqlException extends \RuntimeException
{
    public function __construct(string $operation, public readonly string $dialect, int $offset)
    {
        parent::__construct("Cannot {$operation} ambiguous {$dialect} SQL at byte {$offset}");
    }
}
