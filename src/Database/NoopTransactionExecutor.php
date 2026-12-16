<?php
declare(strict_types=1);

namespace Archetype\Database;

/** Logical scopes for clients without a database transaction. */
final class NoopTransactionExecutor extends AbstractDbTransactionExecutor
{
    #[\Override]
    public function supportsTransactions(): bool
    {
        return false;
    }

    #[\Override]
    protected function beginTransactionImpl(): bool
    {
        return true;
    }

    #[\Override]
    protected function commitImpl(): bool
    {
        return true;
    }

    #[\Override]
    protected function rollBackImpl(): bool
    {
        return true;
    }
}
