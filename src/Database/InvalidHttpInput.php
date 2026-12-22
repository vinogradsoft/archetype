<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal The factory/transport throws with context. Policy checks return a bounded explanation. */
final class InvalidHttpInput extends \RuntimeException
{
    public function __construct(string $message, public readonly string $violation)
    {
        parent::__construct($message);
    }

    public static function option(string $clientName, string $violation): self
    {
        return new self("Http client '{$clientName}' {$violation}", $violation);
    }
}
