<?php
declare(strict_types=1);

namespace Archetype\Tool;

final class ToolException extends \RuntimeException
{
    public const EXIT_GENERIC = 1;
    public const EXIT_INVALID_INPUT = 2;
    public const EXIT_COMPAT_BLOCK = 20;
    public const EXIT_MANUAL_BLOCK = 21;
    public const EXIT_IDEMPOTENCY_BLOCK = 22;
    public const EXIT_ROLLBACK_BLOCK = 23;
    public const EXIT_APPROVAL_BLOCK = 24;
    public const EXIT_IO = 30;
    public const EXIT_DB = 40;
    public const EXIT_HOOK = 41;

    public function __construct(string $message, private readonly int $exitCode = 1)
    {
        parent::__construct($message);
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }
}
