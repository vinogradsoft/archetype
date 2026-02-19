<?php
declare(strict_types=1);

namespace Archetype\Database;

final class NoopTransactionExecutor implements TransactionExecutor, TransactionCapabilitiesProvider
{
    private int $level = 0;

    public function __construct(
        private readonly string $name
    ) {
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        $this->level++;
        return true;
    }

    #[\Override]
    public function commit(): bool
    {
        if ($this->level > 0) {
            $this->level--;
        }
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        if ($this->level > 0) {
            $this->level--;
        }
        return true;
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function getLevel(): int
    {
        return $this->level;
    }

    #[\Override]
    public function supportsTransactions(): bool
    {
        return false;
    }
}
