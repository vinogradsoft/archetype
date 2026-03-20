<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 */
abstract class AbstractDbTransactionExecutor implements TransactionExecutor, TransactionCapabilitiesProvider, TransactionHookExecutor
{
    protected readonly string $name;
    protected int $level = 0;
    /** @var array<int, list<callable():void>> */
    private array $afterCommitCallbacksByLevel = [];
    /** @var array<int, list<callable():void>> */
    private array $afterRollbackCallbacksByLevel = [];

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        if ($this->level === 0) {
            if (!$this->beginTransactionImpl()) {
                return false;
            }
            $this->levelIncrement();
            return true;
        }

        if ($this->supportsSavepoints()) {
            $name = $this->savepointName($this->level + 1);
            if (!$this->createSavepoint($name)) {
                return false;
            }
        }

        $this->levelIncrement();
        return true;
    }

    /**
     */
    abstract protected function beginTransactionImpl(): bool;

    /**
     */
    abstract protected function rollBackImpl(): bool;

    /**
     */
    abstract protected function commitImpl(): bool;

    #[\Override]
    public function commit(): bool
    {
        if ($this->level <= 0) {
            return false; 
        }

        if ($this->level > 1) {
            if ($this->supportsSavepoints()) {
                $name = $this->savepointName($this->level);
                if (!$this->releaseSavepoint($name)) {
                    return false;
                }
            }
            $this->mergeCallbacksToParentLevel($this->level);
            $this->levelDecrement();
            return true;
        }

        if (!$this->commitImpl()) {
            return false;
        }
        $this->levelDecrement(); 
        $this->dispatchAfterCommitCallbacks();
        return true;
    }

    #[\Override]
    public function rollBack(): bool
    {
        if ($this->level <= 0) {
            return false;
        }

        if ($this->level > 1 && $this->supportsSavepoints()) {
            $name = $this->savepointName($this->level);
            if ($this->rollbackToSavepoint($name)) {
                $this->discardCallbacksForLevel($this->level);
                $this->levelDecrement();
                return true;
            }
        }

        $ok = $this->rollBackImpl();
        $this->level = 0;
        $this->dispatchAfterRollbackCallbacks();
        return $ok;
    }

    /**
     * @param callable():void $callback
     */
    public function addAfterCommitCallback(callable $callback): void
    {
        $this->addCallbackForCurrentLevel($this->afterCommitCallbacksByLevel, $callback);
    }

    /**
     * @param callable():void $callback
     */
    public function addAfterRollbackCallback(callable $callback): void
    {
        $this->addCallbackForCurrentLevel($this->afterRollbackCallbacksByLevel, $callback);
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
        return true;
    }

    protected function levelIncrement(): void
    {
        $this->level++;
    }

    protected function levelDecrement(): void
    {
        $this->level--;
        if ($this->level < 0) {
            $this->level = 0;
            throw new \RuntimeException('Неверный уровень транзакции.');
        }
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
        if ($this->level !== 0) {
            try {
                $this->rollBackImpl();
            } catch (\Throwable) {
            }
        }
        $this->clearCallbacks();
    }

    private function dispatchAfterCommitCallbacks(): void
    {
        $callbacks = $this->collectCallbacks($this->afterCommitCallbacksByLevel);
        $this->clearCallbacks();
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
        $callbacks = $this->collectCallbacks($this->afterRollbackCallbacksByLevel);
        $this->clearCallbacks();

        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (\Throwable) {
            }
        }
    }

    /**
     * @param array<int, list<callable():void>> $storage
     * @param callable():void $callback
     */
    private function addCallbackForCurrentLevel(array &$storage, callable $callback): void
    {
        $level = $this->level > 0 ? $this->level : 1;
        if (!isset($storage[$level])) {
            $storage[$level] = [];
        }
        $storage[$level][] = $callback;
    }

    private function mergeCallbacksToParentLevel(int $level): void
    {
        if ($level <= 1) {
            return;
        }
        $parent = $level - 1;
        if (isset($this->afterCommitCallbacksByLevel[$level])) {
            $this->afterCommitCallbacksByLevel[$parent] = array_merge(
                $this->afterCommitCallbacksByLevel[$parent] ?? [],
                $this->afterCommitCallbacksByLevel[$level]
            );
            unset($this->afterCommitCallbacksByLevel[$level]);
        }
        if (isset($this->afterRollbackCallbacksByLevel[$level])) {
            $this->afterRollbackCallbacksByLevel[$parent] = array_merge(
                $this->afterRollbackCallbacksByLevel[$parent] ?? [],
                $this->afterRollbackCallbacksByLevel[$level]
            );
            unset($this->afterRollbackCallbacksByLevel[$level]);
        }
    }

    private function discardCallbacksForLevel(int $level): void
    {
        unset($this->afterCommitCallbacksByLevel[$level], $this->afterRollbackCallbacksByLevel[$level]);
    }

    /**
     * @param array<int, list<callable():void>> $storage
     * @return list<callable():void>
     */
    private function collectCallbacks(array $storage): array
    {
        if ($storage === []) {
            return [];
        }
        ksort($storage, SORT_NUMERIC);
        $callbacks = [];
        foreach ($storage as $bucket) {
            foreach ($bucket as $callback) {
                $callbacks[] = $callback;
            }
        }
        return $callbacks;
    }

    private function clearCallbacks(): void
    {
        $this->afterCommitCallbacksByLevel = [];
        $this->afterRollbackCallbacksByLevel = [];
    }
}
