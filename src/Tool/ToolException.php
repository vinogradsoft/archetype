<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Codegen\Output\OutputException;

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

    public function __construct(
        string $message,
        private readonly int $exitCode = self::EXIT_GENERIC,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }

    public static function output(OutputException $failure): self
    {
        return new self($failure->getMessage(), $failure->io ? self::EXIT_IO : self::EXIT_INVALID_INPUT, $failure);
    }

    /** @return non-empty-list<string> */
    public function messages(): array
    {
        $cause = $this->getPrevious();
        return $cause instanceof OutputException ? $cause->messages : [$this->getMessage()];
    }

    public static function database(\RuntimeException $failure): self
    {
        return new self($failure->getMessage(), self::EXIT_DB, $failure);
    }
}
