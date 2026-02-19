<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 */
abstract class AbstractDbTransactionExecutor implements TransactionExecutor, TransactionCapabilitiesProvider
{
    protected readonly string $name;
    protected int $level = 0;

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
            $this->levelDecrement();
            return true;
        }

        if (!$this->commitImpl()) {
            return false;
        }
        $this->levelDecrement(); 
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
                $this->levelDecrement();
                return true;
            }
        }

        $ok = $this->rollBackImpl();
        $this->level = 0;
        return $ok;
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
    }
}
