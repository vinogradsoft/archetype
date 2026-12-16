<?php
declare(strict_types=1);

namespace Archetype\Database;

/**
 * @internal
 * Experimental internal contract. No BC guarantees until v2.
 */
interface TransactionCapabilitiesProvider
{
    public function supportsTransactions(): bool;

    /** A managed transaction is still active on the underlying connection. */
    public function isTransactionActive(): bool;
}

