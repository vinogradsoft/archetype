<?php
declare(strict_types=1);

namespace Archetype\Database;

use PDO;

final class PdoTransactionExecutor extends AbstractDbTransactionExecutor
{
    private readonly PDO $pdo;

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
        return $this->pdo->beginTransaction();
    }

    #[\Override]
    protected function rollBackImpl(): bool
    {
        return $this->pdo->rollBack();
    }

    #[\Override]
    protected function commitImpl(): bool
    {
        return $this->pdo->commit();
    }

    #[\Override]
    protected function supportsSavepoints(): bool
    {
        return true;
    }

    #[\Override]
    protected function createSavepoint(string $name): bool
    {
        return $this->execSavepoint('SAVEPOINT ' . $name);
    }

    #[\Override]
    protected function releaseSavepoint(string $name): bool
    {
        return $this->execSavepoint('RELEASE SAVEPOINT ' . $name);
    }

    #[\Override]
    protected function rollbackToSavepoint(string $name): bool
    {
        return $this->execSavepoint('ROLLBACK TO SAVEPOINT ' . $name);
    }

    private function execSavepoint(string $sql): bool
    {
        try {
            $this->pdo->exec($sql);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
