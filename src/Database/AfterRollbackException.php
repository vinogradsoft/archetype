<?php
declare(strict_types=1);

namespace Archetype\Database;

/** The database rolled back, but a callback could not restore application state. */
final class AfterRollbackException extends \RuntimeException
{
    public function __construct(
        public readonly \Throwable $callbackFailure,
        ?\Throwable $operation = null
    ) {
        parent::__construct(
            'Transaction after-rollback callback failed: ' . $callbackFailure->getMessage(),
            0,
            $operation ?? $callbackFailure
        );
    }
}
