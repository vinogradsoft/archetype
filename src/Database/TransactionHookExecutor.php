<?php
declare(strict_types=1);

namespace Archetype\Database;

interface TransactionHookExecutor extends TransactionExecutor
{
    /**
     * @param callable():void $callback
     */
    public function addAfterCommitCallback(callable $callback): void;

    /**
     * @param callable():void $callback
     */
    public function addAfterRollbackCallback(callable $callback): void;
}
