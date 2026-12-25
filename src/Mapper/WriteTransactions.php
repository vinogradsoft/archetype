<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\AfterCommitException;
use Archetype\Database\AfterRollbackException;
use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;

/** @internal Owns transaction boundaries. Only a validated flush may be replayed. */
final class WriteTransactions
{
    public ?RetryPolicy $retryPolicy;
    private int $lastFlushRetries = 0;
    private int $totalRetries = 0;

    public function __construct(
        private readonly WriteQueue $queue,
        private readonly TransactionExecutor $executor,
        ?RetryPolicy $retryPolicy,
    ) {
        // Safe default: one immediate retry for deadlock/serialization failures.
        $this->retryPolicy = $retryPolicy ?? RetryPolicy::forDeadlocks(
            maxRetries: 1,
            baseDelayMs: 0,
            maxDelayMs: 0,
            jitter: 0.0
        );
    }

    /**
     * @return array{lastFlushRetries:int,totalRetries:int}
     */
    public function retryStats(): array
    {
        return [
            'lastFlushRetries' => $this->lastFlushRetries,
            'totalRetries' => $this->totalRetries,
        ];
    }

    public function resetRetryStats(): void
    {
        $this->lastFlushRetries = 0;
        $this->totalRetries = 0;
    }

    public function beginFlush(): void
    {
        $this->lastFlushRetries = 0;
    }

    public function flush(FlushOptions $options, FlushExecutor $flush): void
    {
        if ($options->fastSingleStatementEnabled() && $this->executor->getLevel() === 0
            && $flush->supportsSingleStatement()
        ) {
            $flush->write();
            return;
        }

        $write = $this->queue->pending->count() > 0 ? $flush->write(...) : null;
        $this->executeWrites($options, 'flush', $write, $flush);
    }

    /** @param callable(TransactionScope):void $write */
    public function bulk(FlushOptions $options, callable $write): void
    {
        $this->executeWrites($options, 'bulk operation', $write);
    }

    /** @param callable(TransactionScope):mixed $operation */
    public function transactional(callable $operation): mixed
    {
        $this->assertTransactionsSupported('transactional');
        return $this->runTransaction($operation, clone $this->queue->pending);
    }

    private function shouldUseOuterTransaction(FlushOptions $options): bool
    {
        return match ($options->transactionScope()) {
            FlushOptions::TRANSACTION_NONE => true,
            FlushOptions::TRANSACTION_JOIN_EXISTING => $this->executor->getLevel() > 0,
            default => false,
        };
    }

    /** @param (callable(TransactionScope):void)|null $write */
    private function executeWrites(
        FlushOptions $options,
        string $context,
        ?callable $write,
        ?FlushExecutor $flush = null,
    ): void {
        $begin = !$this->shouldUseOuterTransaction($options);
        if ($begin) {
            $this->assertTransactionsSupported($context);
        }
        if ($write === null) {
            return;
        }

        $tx = $this->executor;
        $operation = function (TransactionScope $scope) use ($write): void {
            $tx = $scope->executor;
            if (!$tx instanceof TransactionHookExecutor || $tx->getLevel() === 0) {
                $write($scope);
                return;
            }
            $this->queue->registry->getIdentityMap()->trackWrites(
                $scope,
                fn(TransactionScope $scope) => $this->queue->registry->getSnapshotMap()->trackWrites($scope, $write)
            );
        };
        if ($begin) {
            $this->runTransaction($operation, $this->queue->pending, $flush);
        } else {
            $incoming = $this->queue->pending;
            try {
                $operation(new TransactionScope($tx));
            } catch (\Throwable $error) {
                $this->queue->pending = $incoming;
                throw $error;
            }
        }
    }

    /** @param callable(TransactionScope):mixed $operation */
    private function runTransaction(
        callable $operation,
        PendingChanges $restoreOnRollback,
        ?FlushExecutor $flush = null,
    ): mixed {
        $tx = $this->executor;
        $retry = $flush === null ? null : $this->retryPolicy;
        $parentId = $retry === null ? null : $tx->getScopeId();
        for ($attempt = 0; ; $attempt++) {
            if (!$tx->beginTransaction()) {
                throw new \RuntimeException('Failed to begin transaction');
            }

            $scope = new TransactionScope($tx);
            $committing = false;
            try {
                $result = $operation($scope);
                $committing = true;
                if (!$scope->commit()) {
                    throw new \RuntimeException('Failed to commit transaction');
                }
                return $result;
            } catch (\Throwable $e) {
                if ($committing && $e instanceof AfterCommitException) {
                    throw $e;
                }
                $this->queue->pending = $restoreOnRollback;
                $batch = clone $restoreOnRollback;
                try {
                    $rolledBack = $scope->rollBack();
                } catch (AfterRollbackException $failure) {
                    throw new AfterRollbackException($failure->callbackFailure, $e);
                } catch (\Throwable $failure) {
                    throw new \RuntimeException(
                        'Unable to confirm rollback after ' . $e::class . '. ' . $failure->getMessage(),
                        0,
                        $e
                    );
                }
                // Savepoint rollback can end the parent, and a hook can replace it at the same depth.
                if (!$rolledBack || $retry === null || $tx->getScopeId() !== $parentId
                    || !$retry->shouldRetry($e, $attempt)
                    || !$this->queue->pending->sameBatch($batch)) {
                    throw $e;
                }
                // Rollback hooks can change IDs even when the scheduled instances are unchanged.
                $flush->resetMappers();
                $flush->validateScheduledIdentities(false);
                $flush->validateWriteContexts();
                $delay = $retry->delayMs($attempt);
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
                $this->lastFlushRetries++;
                $this->totalRetries++;
            }
        }
    }

    private function assertTransactionsSupported(string $context): void
    {
        if (!$this->executor instanceof TransactionCapabilitiesProvider) {
            return;
        }
        if ($this->executor->supportsTransactions()) {
            return;
        }
        $name = $this->executor->getName();
        throw new \RuntimeException(
            "Transaction executor '{$name}' does not support transactions ({$context})"
        );
    }
}
