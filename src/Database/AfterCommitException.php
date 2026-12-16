<?php
declare(strict_types=1);

namespace Archetype\Database;

/** The transaction has committed. Retrying the write would duplicate it. */
final class AfterCommitException extends \RuntimeException
{
    public function __construct(\Throwable $cause)
    {
        parent::__construct('Transaction after-commit callback failed: ' . $cause->getMessage(), 0, $cause);
    }
}
