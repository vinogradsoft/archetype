<?php
declare(strict_types=1);

namespace Archetype\Tool;

use Archetype\Database\AfterCommitException;
use Archetype\Database\Client;
use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionScope;

/** @internal Execute one migration on a dedicated connection. */
final readonly class SchemaMigrationExecutor
{
    public function __construct(private Client $client)
    {
    }

    /**
     * A null result means a successful migration was skipped.
     * @return array{attempts:int,startedAt:string,finishedAt:string,status:string,error:?string,errors:list<string>}|null
     */
    public function execute(SchemaMigration $migration): ?array
    {
        if (!$migration->isExecutable()) {
            throw new \LogicException('Only an executable migration may open a transaction or write history.');
        }
        $tx = $this->client->getTransactionManager();
        if ($tx->getLevel() !== 0) {
            throw new ToolException('Schema apply requires a connection outside a transaction.', ToolException::EXIT_DB);
        }

        $log = new SchemaMigrationLog($this->client, $migration);
        try {
            $previous = $log->prepare();
        } catch (\Throwable $failure) {
            throw self::failure('Cannot prepare migration history: ' . $failure->getMessage(), $failure);
        }
        $options = $migration->options;
        if (!$options->force && $previous !== null) {
            $status = SchemaMigrationHistory::normalizeStatus($previous);
            if ($status === 'success') {
                return null;
            }
            if ($status !== 'failed') {
                throw new ToolException(
                    "Migration status is {$status}. Check the database and concurrent runs before using --force.",
                    ToolException::EXIT_DB
                );
            }
        }

        $retry = new RetryPolicy($options->retryAttempts, $options->retryBaseDelayMs, $options->retryMaxDelayMs);
        for ($attempt = 0; ; $attempt++) {
            try {
                $started = $log->start($previous);
            } catch (\Throwable $failure) {
                throw self::failure('Cannot start migration history: ' . $failure->getMessage(), $failure);
            }

            $scope = null;
            try {
                if ($migration->transactional) {
                    if (!$tx->beginTransaction()) {
                        throw new \RuntimeException('Failed to begin transaction for schema apply');
                    }
                    $scope = new TransactionScope($tx);
                    if ($options->lockTimeoutSeconds > 0) {
                        $ms = $options->lockTimeoutSeconds * 1000;
                        $this->client->update("SET LOCAL lock_timeout = '{$ms}ms'");
                    }
                }
                [$errors, $cause] = $this->executeStatements($migration);
                $afterCommit = $scope !== null ? self::commit($scope) : null;
            } catch (\Throwable $failure) {
                $this->recordFailure($log, $scope, $failure);
                // Only a failed begin or a confirmed rollback can leave all SQL safe to repeat.
                if (!$migration->transactional || !$retry->shouldRetry($failure, $attempt)) {
                    throw self::failure($failure->getMessage(), $failure);
                }
                $previous = 'failed';
                $delay = $retry->delayMs($attempt);
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
                continue;
            }

            // Neither a failed callback nor a failed final history write can undo committed SQL.
            $status = $errors === [] ? 'success' : 'failed';
            $error = $errors === [] ? null : implode("\n", $errors);
            $finished = self::finish($log, $status, $error, $afterCommit ?? $cause);
            if ($afterCommit !== null) {
                throw self::failure($afterCommit->getMessage(), $afterCommit);
            }
            return [
                'attempts' => $attempt + 1,
                'startedAt' => $started,
                'finishedAt' => $finished,
                'status' => $status,
                'error' => $error,
                'errors' => $errors,
            ];
        }
    }

    /** @return array{list<string>,?\Throwable} */
    private function executeStatements(SchemaMigration $migration): array
    {
        $errors = [];
        $cause = null;
        foreach ($migration->statements as $index => $statement) {
            try {
                $this->client->update($statement);
            } catch (\Throwable $failure) {
                if ($migration->options->stopOnError) {
                    throw $failure;
                }
                $cause ??= $failure;
                $errors[] = sprintf('#%d %s', $index + 1, $failure->getMessage());
            }
        }
        return [$errors, $cause];
    }

    private static function commit(TransactionScope $scope): ?AfterCommitException
    {
        try {
            if (!$scope->commit()) {
                throw new \RuntimeException('Failed to commit schema apply transaction');
            }
            return null;
        } catch (AfterCommitException $callback) {
            return $callback;
        }
    }

    /** Return only when the failure is recorded and the connection can be reused. */
    private function recordFailure(SchemaMigrationLog $log, ?TransactionScope $scope, \Throwable $failure): void
    {
        $rollback = self::rollbackError($scope);
        $message = $failure->getMessage();
        if ($rollback !== null) {
            $message .= ' | ' . $rollback;
        }
        if ($this->client->getTransactionManager()->getLevel() !== 0) {
            throw self::failure($message . ' | Cannot finalize history inside an active transaction.', $failure);
        }
        self::finish($log, $rollback === null ? 'failed' : 'unknown', $message, $failure);
        if ($rollback !== null) {
            throw self::failure($message, $failure);
        }
    }

    private static function rollbackError(?TransactionScope $scope): ?string
    {
        try {
            return $scope === null || $scope->rollBack() ? null : 'Transaction rollback not confirmed';
        } catch (\Throwable $failure) {
            return 'Transaction rollback failed: ' . $failure->getMessage();
        }
    }

    private static function finish(SchemaMigrationLog $log, string $status, ?string $error, ?\Throwable $cause): string
    {
        try {
            return $log->finish($status, $error);
        } catch (\Throwable $failure) {
            $detail = $error ?? $cause?->getMessage() ?? 'SQL completed';
            throw self::failure($detail . ' | Cannot finalize migration history: ' . $failure->getMessage(), $cause ?? $failure);
        }
    }

    private static function failure(string $message, \Throwable $cause): ToolException
    {
        return new ToolException('Schema apply failed: ' . $message, ToolException::EXIT_DB, $cause);
    }
}
