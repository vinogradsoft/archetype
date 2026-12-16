<?php
declare(strict_types=1);

namespace Archetype\Database;

use PDO;
use PDOException;

final class PdoTransactionExecutor extends AbstractDbTransactionExecutor
{
    private readonly PDO $pdo;
    private ?PDOException $postgresFailure = null;
    private ?PDOException $serverRollback = null;

    /**
     * @param string $name
     * @param PDO $pdo
     */
    public function __construct(string $name, PDO $pdo)
    {
        $this->pdo = $pdo;
        parent::__construct($name);
    }

    #[\Override]
    protected function beginTransactionImpl(): bool
    {
        $this->postgresFailure = null;
        $this->serverRollback = null;
        return $this->pdo->beginTransaction();
    }

    /** @internal Record only failures that affect the managed transaction. */
    public function recordStatementFailure(?string $driver, PDOException $error): void
    {
        if ($this->getLevel() === 0) {
            return;
        }
        if ($driver === 'pgsql') {
            // A local PDO binding error can precede the SQL that aborts the transaction.
            // Keep the first server error through subsequent 25P02 responses.
            if ($this->postgresFailure === null || str_starts_with((string)$this->postgresFailure->getCode(), 'HY')) {
                $this->postgresFailure = $error;
            }
        } elseif ($driver === 'mysql' && ($error->errorInfo[1] ?? null) === 1213) {
            // InnoDB rolls back the victim. PDO can still report an active transaction.
            $this->serverRollback = $error;
        }
    }

    /** @internal Never let the next statement silently execute in autocommit mode. */
    public function assertUsable(): void
    {
        if ($this->serverRollback !== null) {
            throw $this->serverRollback;
        }
        if ($this->getLevel() > 0 && !$this->pdo->inTransaction()) {
            throw new \LogicException('The managed transaction is no longer active on the connection.');
        }
    }

    /** A server-side implicit commit can end the transaction before the managed scope exits. */
    #[\Override]
    public function isTransactionActive(): bool
    {
        return $this->getLevel() > 0 && $this->serverRollback === null && $this->pdo->inTransaction();
    }

    #[\Override]
    protected function rollBackImpl(): bool
    {
        $this->postgresFailure = null;
        $confirmed = $this->serverRollback !== null;
        $this->serverRollback = null;
        // Let the executor unwind the scope without masking the original error with a second rollback.
        return $this->pdo->inTransaction() ? $this->pdo->rollBack() : $confirmed;
    }

    #[\Override]
    protected function assertCommitReady(): void
    {
        $this->assertUsable();
        if ($this->postgresFailure !== null) {
            // A local binding error can leave PostgreSQL usable. Probe only when
            // the caller caught an exception and still requested a commit.
            try {
                $this->pdo->exec('SELECT 1');
            } catch (PDOException $error) {
                throw $error->getCode() === '25P02' ? $this->postgresFailure : $error;
            }
            $this->postgresFailure = null;
        }
    }

    #[\Override]
    protected function commitImpl(): bool
    {
        $this->assertCommitReady();
        try {
            return $this->pdo->commit();
        } catch (PDOException $error) {
            // PostgreSQL ends the transaction itself on a deferred constraint
            // violation or serialization failure. A lost connection is ambiguous.
            $state = (string)$error->getCode();
            if ((str_starts_with($state, '23') || in_array($state, ['40001', '40P01'], true))
                && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                && !$this->pdo->inTransaction()) {
                $this->serverRollback = $error;
            }
            throw $error;
        }
    }

    #[\Override]
    protected function supportsSavepoints(): bool
    {
        return true;
    }

    #[\Override]
    protected function createSavepoint(string $name): bool
    {
        $this->assertUsable();
        return $this->execSavepoint('SAVEPOINT ' . $name);
    }

    #[\Override]
    protected function releaseSavepoint(string $name): bool
    {
        $this->assertUsable();
        return $this->execSavepoint('RELEASE SAVEPOINT ' . $name);
    }

    #[\Override]
    protected function rollbackToSavepoint(string $name): bool
    {
        if ($this->serverRollback !== null || !$this->pdo->inTransaction()) {
            return false;
        }
        $ok = $this->execSavepoint('ROLLBACK TO SAVEPOINT ' . $name);
        if ($ok) {
            $this->postgresFailure = null;
        }
        return $ok;
    }

    private function execSavepoint(string $sql): bool
    {
        try {
            return $this->pdo->exec($sql) !== false;
        } catch (\Throwable) {
            return false;
        }
    }
}
