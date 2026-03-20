<?php
declare(strict_types=1);

namespace Archetype\Database;

final class NoopTransactionExecutor implements TransactionExecutor, TransactionCapabilitiesProvider, TransactionHookExecutor
{
    private int $level = 0;
    /** @var list<callable():void> */
    private array $afterCommitCallbacks = [];
    /** @var list<callable():void> */
    private array $afterRollbackCallbacks = [];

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
            if ($this->level === 0) {
                $this->dispatchAfterCommitCallbacks();
            }
        }
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        if ($this->level > 0) {
            $this->level = 0;
            $this->dispatchAfterRollbackCallbacks();
        }
        return true;
    }

    /**
     * @param callable():void $callback
     */
    #[\Override]
    public function addAfterCommitCallback(callable $callback): void
    {
        $this->afterCommitCallbacks[] = $callback;
    }

    /**
     * @param callable():void $callback
     */
    #[\Override]
    public function addAfterRollbackCallback(callable $callback): void
    {
        $this->afterRollbackCallbacks[] = $callback;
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

    private function dispatchAfterCommitCallbacks(): void
    {
        $callbacks = $this->afterCommitCallbacks;
        $this->afterCommitCallbacks = [];
        $this->afterRollbackCallbacks = [];
        $firstError = null;
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable $e) {
                if ($firstError === null) {
                    $firstError = $e;
                }
            }
        }
        if ($firstError !== null) {
            throw new \RuntimeException(
                'Transaction after-commit callback failed: ' . $firstError->getMessage(),
                0,
                $firstError
            );
        }
    }

    private function dispatchAfterRollbackCallbacks(): void
    {
        $callbacks = $this->afterRollbackCallbacks;
        $this->afterRollbackCallbacks = [];
        $this->afterCommitCallbacks = [];
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable) {
            }
        }
    }
}
