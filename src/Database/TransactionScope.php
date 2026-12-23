<?php
declare(strict_types=1);

namespace Archetype\Database;

/** @internal Pin the original transaction or savepoint across calls to application code. */
final readonly class TransactionScope
{
    public int $level;
    private ?int $id;

    /** Check the writing connection before SQL. Only autocommit can publish inline. */
    public static function activeHooks(TransactionExecutor $executor): ?TransactionHookExecutor
    {
        if ($executor->getLevel() === 0) {
            return null;
        }
        if (!$executor instanceof TransactionHookExecutor) {
            throw new \LogicException('Managed writes in an active transaction require transaction hooks.');
        }
        return $executor;
    }

    /** A single snapshot for several statements cannot follow independent commits. */
    public static function sharedWriter(TransactionExecutor $first, TransactionExecutor ...$others): TransactionExecutor
    {
        foreach ($others as $other) {
            if ($first !== $other && ($first->getLevel() > 0 || $other->getLevel() > 0)) {
                throw new \LogicException('Statements for one managed identity require a common transaction executor.');
            }
        }
        return $first;
    }

    public function __construct(public TransactionExecutor $executor)
    {
        $this->level = $executor->getLevel();
        $this->id = self::captureId($executor, $this->level);
    }

    /** Binding needs only the ID. No rollback or savepoint management. */
    public static function captureId(TransactionExecutor $executor, ?int $level = null): ?int
    {
        $level ??= $executor->getLevel();
        return $level === 0 ? null : ($executor->getScopeId($level)
            ?? throw new \LogicException('Missing ID for an active transaction level.'));
    }

    public static function assertId(TransactionExecutor $executor, ?int $id, ?int $level = null): void
    {
        if ($executor->getScopeId($level) !== $id) {
            throw new \LogicException('The transaction level changed or was replaced inside a managed operation.');
        }
    }

    public function assertCurrent(bool $allowNested = false): void
    {
        self::assertId($this->executor, $this->id, $allowNested ? $this->level : null);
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
