<?php
declare(strict_types=1);

namespace Archetype\Database;

interface TransactionHookExecutor extends TransactionExecutor
{
    /**
     * Runs after the outer commit. Synchronize shared state before notifying observers,
     * preserving registration order in each group. Rollback discards both groups.
     *
     * @param callable():void $callback
     */
    public function addAfterCommitCallback(callable $callback, bool $synchronize = false): void;

    /**
     * Runs in reverse registration order when this scope rolls back.
     * Releasing a savepoint transfers its callbacks to the parent scope.
     * rollBack() reports the first failure as AfterRollbackException after all callbacks run.
     *
     * @param callable():void $callback
     */
    public function addAfterRollbackCallback(callable $callback): void;
}
