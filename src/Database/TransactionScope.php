<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal Pin the original transaction or savepoint across calls to application code. */
final readonly class TransactionScope
{
    private int $level;
    private ?int $id;

    public function __construct(public TransactionExecutor $executor)
    {
        $this->level = $executor->getLevel();
        $this->id = $executor->getScopeId($this->level);
        if ($this->level > 0 && $this->id === null) {
            throw new \LogicException('Missing ID for an active transaction level.');
        }
    }

    public function assertCurrent(bool $allowNested = false): void
    {
        // During hydration or graph writes a balanced savepoint may temporarily be above us.
        $level = $allowNested ? $this->level : null;
        if ($this->executor->getScopeId($level) !== $this->id) {
            throw new \LogicException('The transaction level changed or was replaced inside a managed operation.');
        }
    }

    /** A driver can release a lock without changing the executor's stack. */
    public function assertLock(?string $context = null): void
    {
        $this->assertCurrent();
        $tx = $this->executor;
        if ($this->id === null || ($tx instanceof TransactionCapabilitiesProvider && !$tx->isTransactionActive())) {
            $suffix = $context === null ? '' : " ({$context})";
            throw new \LogicException("Pessimistic lock requires an active transaction on '{$tx->getName()}'{$suffix}");
        }
    }

    /**
     * A locked cursor must not yield another row after its transaction or savepoint closes.
     *
     * @template K of array-key
     * @template T
     * @param iterable<K, T> $cursor
     * @return \Generator<K, T>
     */
    public function guardLockedRows(iterable $cursor): \Generator
    {
        $rows = $cursor;
        unset($cursor);
        $this->assertLock();
        foreach ($rows as $key => $row) {
            $this->assertLock();
            yield $key => $row;
            $this->assertLock();
        }
    }

    public function commit(): bool
    {
        $this->assertCurrent();
        return $this->executor->commit();
    }

    /** Unwind unfinished savepoints, stopping before the caller's transaction. */
    public function rollBack(): bool
    {
        $level = $this->executor->getLevel();
        $failure = null;
        while ($this->id !== null && $this->executor->getScopeId($this->level) === $this->id) {
            try {
                if (!$this->executor->rollBack()) {
                    return false;
                }
            } catch (AfterRollbackException $error) {
                // The scope was rolled back. Keep unwinding our other levels.
                $failure ??= $error;
            }
            if ($level === $this->level) {
                if ($failure !== null) {
                    throw $failure;
                }
                return true;
            }
            $next = $this->executor->getLevel();
            if ($next >= $level) {
                return false;
            }
            $level = $next;
        }
        return false;
    }
}
