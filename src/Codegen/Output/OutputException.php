<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

/** @internal */
final class OutputException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $io = false)
    {
        parent::__construct($message);
    }
}
