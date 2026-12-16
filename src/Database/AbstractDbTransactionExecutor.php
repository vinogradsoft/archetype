<?php
declare(strict_types=1);

namespace Archetype\Database;

abstract class AbstractDbTransactionExecutor implements TransactionExecutor, TransactionCapabilitiesProvider, TransactionHookExecutor
{
    protected readonly string $name;
    private int $nextScopeId = 0;
    /** @var list<int> */
    private array $scopes = [];
    /** @var array<int, array<'sync'|'commit'|'rollback', list<callable():void>>> */
    private array $callbacks = [];

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        $level = $this->getLevel();
        if ($level === 0) {
            if (!$this->beginTransactionImpl()) {
                return false;
            }
        } elseif ($this->supportsSavepoints() && !$this->createSavepoint($this->savepointName($level + 1))) {
            return false;
        }

        $this->scopes[] = ++$this->nextScopeId;
        return true;
    }

    abstract protected function beginTransactionImpl(): bool;

    abstract protected function rollBackImpl(): bool;

    abstract protected function commitImpl(): bool;

    /** Detect failures already known before a coordinator commits the first participant. */
    protected function assertCommitReady(): void
    {
        if (!$this->isTransactionActive()) {
            throw new \LogicException('Transaction is no longer active for ' . $this->getName());
        }
    }

    #[\Override]
    public function commit(): bool
    {
        $level = $this->getLevel();
        if ($level === 0) {
            return false;
        }

        if ($level > 1) {
            if ($this->supportsSavepoints()) {
                $name = $this->savepointName($level);
                if (!$this->releaseSavepoint($name)) {
                    return false;
                }
            }
            $this->mergeCallbacksToParentLevel($level);
            array_pop($this->scopes);
            return true;
        }

        $callbackFailure = null;
        try {
            if (!$this->commitImpl()) {
                return false;
            }
        } catch (AfterCommitException $e) {
            // A composite executor may already have run its participants' hooks.
            $callbackFailure = $e;
        }
        array_pop($this->scopes);
        $this->dispatchAfterCommitCallbacks($callbackFailure);
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        $level = $this->getLevel();
        if ($level === 0) {
            return false;
        }

        if ($level > 1 && $this->supportsSavepoints()) {
            $name = $this->savepointName($level);
            // ROLLBACK TO keeps the savepoint itself alive.
            if ($this->rollbackToSavepoint($name) && $this->releaseSavepoint($name)) {
                array_pop($this->scopes);
                $this->dispatchAfterRollbackCallbacks($level);
                return true;
            }
        }

        $callbackFailure = null;
        try {
            $ok = $this->rollBackImpl();
        } catch (AfterRollbackException $error) {
            // A participant already rolled back. The coordinator still owns its own callbacks.
            $ok = true;
            $callbackFailure = $error;
        } catch (\Throwable $failure) {
            $this->finishRollback(false);
            throw $failure;
        }
        $this->finishRollback($ok, $callbackFailure);
        return $ok;
    }

    final protected function finishRollback(bool $confirmed, ?AfterRollbackException $failure = null): void
    {
        $this->scopes = [];
        if ($confirmed) {
            $this->dispatchAfterRollbackCallbacks(null, $failure);
        } else {
            // The server may already have committed. Neither outcome is confirmed.
            $this->callbacks = [];
        }
    }

    /**
     * @param callable():void $callback
     */
    #[\Override]
    public function addAfterCommitCallback(callable $callback, bool $synchronize = false): void
    {
        $this->callbacks[max(1, $this->getLevel())][$synchronize ? 'sync' : 'commit'][] = $callback;
    }

    /**
     * @param callable():void $callback
     */
    #[\Override]
    public function addAfterRollbackCallback(callable $callback): void
    {
        $this->callbacks[max(1, $this->getLevel())]['rollback'][] = $callback;
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function getLevel(): int
    {
        return count($this->scopes);
    }

    #[\Override]
    public function getScopeId(?int $level = null): ?int
    {
        $level ??= count($this->scopes);
        return $level > 0 ? ($this->scopes[$level - 1] ?? null) : null;
    }

    #[\Override]
    public function supportsTransactions(): bool
    {
        return true;
    }

    #[\Override]
    public function isTransactionActive(): bool
    {
        return $this->getLevel() > 0 && $this->supportsTransactions();
    }

    protected function supportsSavepoints(): bool
    {
        return false;
    }

    protected function createSavepoint(string $name): bool
    {
        return false;
    }

    protected function releaseSavepoint(string $name): bool
    {
        return false;
    }

    protected function rollbackToSavepoint(string $name): bool
    {
        return false;
    }

    private function savepointName(int $level): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_]/', '_', $this->name) ?? 'tx';
        return 'sp_' . $safe . '_' . $level;
    }

    public function __destruct()
    {
        if ($this->getLevel() !== 0) {
            try {
                $this->rollBackImpl();
            } catch (\Throwable) {
            }
        }
        $this->callbacks = [];
    }

    private function dispatchAfterCommitCallbacks(?AfterCommitException $failure): void
    {
        // A listener may start another transaction on this executor.
        $sync = $this->callbacks[1]['sync'] ?? [];
        $observers = $this->callbacks[1]['commit'] ?? [];
        $this->callbacks = [];
        foreach ([$sync, $observers] as $group) {
            foreach ($group as $callback) {
                try {
                    $callback();
                } catch (\Throwable $e) {
                    $failure ??= new AfterCommitException($e);
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function dispatchAfterRollbackCallbacks(?int $level, ?AfterRollbackException $failure = null): void
    {
        if ($level === null) {
            // A failed savepoint rollback may unwind several levels at once.
            krsort($this->callbacks, SORT_NUMERIC);
            $groups = array_column($this->callbacks, 'rollback');
            $this->callbacks = [];
        } else {
            $groups = [$this->callbacks[$level]['rollback'] ?? []];
            unset($this->callbacks[$level]);
        }

        foreach ($groups as $callbacks) {
            for ($i = count($callbacks) - 1; $i >= 0; --$i) {
                try {
                    $callbacks[$i]();
                } catch (\Throwable $error) {
                    $failure ??= new AfterRollbackException($error);
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function mergeCallbacksToParentLevel(int $level): void
    {
        foreach ($this->callbacks[$level] ?? [] as $group => $callbacks) {
            foreach ($callbacks as $callback) {
                $this->callbacks[$level - 1][$group][] = $callback;
            }
        }
        unset($this->callbacks[$level]);
    }
}
