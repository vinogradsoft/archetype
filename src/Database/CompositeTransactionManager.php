<?php
declare(strict_types=1);

namespace Archetype\Database;

final class CompositeTransactionManager extends AbstractDbTransactionExecutor
{
    /** @var array<int, TransactionExecutor> */
    private array $transactions = [];
    /** @var array<int, TransactionScope> */
    private array $active = [];

    /**
     * @param string $name
     * @param TransactionExecutor[] $transactions
     */
    public function __construct(string $name, array $transactions)
    {
        parent::__construct($name);

        if ($transactions === []) {
            throw new \InvalidArgumentException('A composite transaction requires at least one participant.');
        }
        foreach ($transactions as $tx) {
            if ($tx instanceof TransactionCapabilitiesProvider && !$tx->supportsTransactions()) {
                throw new \InvalidArgumentException('Transactions are not supported by ' . $tx->getName());
            }
            $this->transactions[spl_object_id($tx)] = $tx;
        }
    }

    #[\Override]
    protected function beginTransactionImpl(): bool
    {
        $failure = null;
        try {
            foreach ($this->transactions as $id => $tx) {
                if (!$tx->beginTransaction()) {
                    break;
                }
                $this->active[$id] = new TransactionScope($tx);
            }
        } catch (\Throwable $error) {
            $failure = $error;
        }
        if (count($this->active) === count($this->transactions)) {
            return true;
        }
        [$failed, $callbackFailure] = $this->rollbackActive();
        if ($failed !== []) {
            throw new \RuntimeException('Composite begin failed and rollback failed for ' . implode(', ', $failed), 0, $failure);
        }
        if ($callbackFailure !== null) {
            throw new AfterRollbackException($callbackFailure->callbackFailure, $failure);
        }
        if ($failure !== null) {
            throw $failure;
        }
        return false;
    }

    #[\Override]
    protected function assertCommitReady(): void
    {
        parent::assertCommitReady();
        foreach ($this->active as $scope) {
            $scope->assertCurrent();
            $participant = $scope->executor;
            if ($participant instanceof AbstractDbTransactionExecutor) {
                $participant->assertCommitReady();
            } elseif ($participant instanceof TransactionCapabilitiesProvider && !$participant->isTransactionActive()) {
                throw new \LogicException('Transaction is no longer active for ' . $participant->getName());
            }
        }
    }

    #[\Override]
    protected function commitImpl(): bool
    {
        $callbackFailure = null;
        try {
            $this->assertCommitReady();
            foreach ($this->active as $id => $scope) {
                try {
                    if (!$scope->commit()) {
                        throw new \RuntimeException('Participant did not confirm commit.');
                    }
                } catch (AfterCommitException $e) {
                    $callbackFailure ??= $e;
                }
                unset($this->active[$id]);
            }
        } catch (\Throwable $error) {
            $allActive = count($this->active) === count($this->transactions);
            [$failed, $rollbackFailure] = $this->rollbackActive();
            try {
                $this->finishRollback($allActive && $failed === [], $rollbackFailure);
            } catch (AfterRollbackException $failure) {
                throw new AfterRollbackException($failure->callbackFailure, $error);
            }
            $message = 'Composite commit failed for ' . ($scope->executor ?? $this)->getName() . '.';
            if (!$allActive || $failed !== []) {
                $message .= ' A partial commit may have occurred.';
            }
            if ($failed !== []) {
                $message .= ' Rollback failed for ' . implode(', ', $failed) . '.';
            }
            if ($rollbackFailure !== null) {
                $message .= ' ' . $rollbackFailure->getMessage();
            }
            throw new \RuntimeException($message, 0, $error);
        }

        if ($callbackFailure !== null) {
            throw $callbackFailure;
        }
        return true;
    }

    #[\Override]
    protected function rollBackImpl(): bool
    {
        [$failed, $callbackFailure] = $this->rollbackActive();
        if ($failed !== []) {
            throw new \RuntimeException('Composite rollback failed for: ' . implode(', ', $failed));
        }
        if ($callbackFailure !== null) {
            throw $callbackFailure;
        }
        return true;
    }

    /** @return array{list<string>, ?AfterRollbackException} Unconfirmed participants and first failed callback. */
    private function rollbackActive(): array
    {
        $failed = [];
        $callbackFailure = null;
        foreach (array_reverse($this->active, true) as $id => $scope) {
            unset($this->active[$id]);
            try {
                if ($scope->rollBack()) {
                    continue;
                }
            } catch (AfterRollbackException $error) {
                $callbackFailure ??= $error;
                continue;
            } catch (\Throwable) {
                // Other participants still hold their own transactions.
            }
            $failed[] = $scope->executor->getName();
        }
        return [$failed, $callbackFailure];
    }

    #[\Override]
    public function getName(): string
    {
        $childNames = array_map(static fn(TransactionExecutor $tx): string => $tx->getName(), $this->transactions);
        sort($childNames, SORT_STRING);
        return $this->name . (empty($childNames) ? '' : '_' . implode('_', $childNames));
    }
}
