<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Ir\StatementIr;

/** @internal Keep the selected statement for source attribution after XML merging. */
final class StatementPlanException extends \RuntimeException
{
    public function __construct(public readonly StatementIr $statement, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
