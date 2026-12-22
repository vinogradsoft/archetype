<?php
declare(strict_types=1);

namespace Archetype\Codegen\Output;

/** @internal */
final class OutputException extends \RuntimeException
{
    /** @var non-empty-list<string> Keep each recovery record independently printable. */
    public readonly array $messages;

    /** @param list<string> $details */
    public function __construct(
        string $message,
        public readonly bool $io = false,
        ?\Throwable $previous = null,
        array $details = [],
    ) {
        $this->messages = [$message, ...$details];
        parent::__construct(implode(' ', $this->messages), 0, $previous);
    }
}
