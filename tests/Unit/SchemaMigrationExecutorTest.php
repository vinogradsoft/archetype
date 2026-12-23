<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AfterCommitException;
use Archetype\Database\Client;
use Archetype\Tool\SchemaMigration;
use Archetype\Tool\SchemaMigrationExecutor;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class SchemaMigrationExecutorTest extends TestCase
{
    private Client $client;
    private SchemaTestTransaction $tx;
    private array $executed = [];
    private array $history = [];
    private array $opposite = [];
    private array $statusWrites = [];
    private array $failures = [];
    private array $unchanged = [];
    private int $statusReads = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tx = new SchemaTestTransaction();
        $this->client = $this->createMock(Client::class);
        $this->client->method('getTransactionManager')->willReturn($this->tx);
        $this->client->method('select')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'information_schema.columns')) {
                $this->inject('prepare');
                return [];
            }
            self::assertStringContainsString('FROM schema_migrations', $sql);
            $this->statusReads++;
            $rows = $this->history === [] ? [] : [$this->history + ['direction' => 'up']];
            if ($this->opposite !== []) {
                array_unshift($rows, $this->opposite + ['direction' => 'down']);
            }
            return $rows;
        });
        $this->client->method('insert')->willReturnCallback(function (string $sql, array $values): array {
            self::assertStringContainsString('INSERT INTO schema_migrations', $sql);
            $this->record($values);
            return ['lastInsertId' => null, 'rowCount' => 1, 'rows' => []];
        });
        $this->client->method('update')->willReturnCallback(function (string $sql, ?array $values = null): array {
            if (str_starts_with($sql, 'UPDATE schema_migrations')) {
                if (isset($this->unchanged[$values['status']])) {
                    $this->history = $this->unchanged[$values['status']];
                    return ['rowCount' => 0];
                }
                $this->record($values);
            } elseif (!str_contains($sql, 'schema_migrations')) {
                $this->executed[] = $sql;
                $this->inject($sql);
            }
            return ['rowCount' => 1];
        });
    }

    private function record(array $values): void
    {
        $status = $values['status'];
        $this->statusWrites[] = [$status, $this->tx->getLevel()];
        $this->inject($status);
        $this->history = $values;
    }

    private function inject(string $event): void
    {
        if (isset($this->failures[$event])) {
            $failure = $this->failures[$event];
            unset($this->failures[$event]);
            throw $failure;
        }
    }

    private function execute(string $scope = 'auto', int $retry = 1, bool $force = false, bool $stop = true): ?array
    {
        $options = new SchemaOptions('apply', txScope: $scope, lockTimeoutSeconds: 0, stopOnError: $stop,
            retryAttempts: $retry, retryBaseDelayMs: 1, force: $force);
        $migration = new SchemaMigration($options, 'pgsql', ['one', 'two', 'three'], ['undo']);
        return (new SchemaMigrationExecutor($this->client))->execute($migration);
    }

    private function failure(string $scope = 'auto'): ToolException
    {
        try {
            $this->execute($scope);
            self::fail('The migration must fail without replaying SQL.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_DB, $error->exitCode());
            return $error;
        }
    }

    public static function nonExecutableMigrations(): iterable
    {
        yield 'dry run' => [new SchemaOptions('apply', dryRun: true), 'pgsql', ['one']];
        yield 'preflight' => [new SchemaOptions('apply', preflightOnly: true), 'pgsql', ['one']];
        yield 'empty' => [new SchemaOptions('apply'), 'pgsql', []];
        yield 'unsupported transaction' => [new SchemaOptions('apply', txScope: 'all'), 'mysql', ['one']];
    }

    /** @dataProvider nonExecutableMigrations */
    public function testExecutorRefusesAnInapplicableMigrationBeforeTouchingHistory(
        SchemaOptions $options, string $driver, array $statements
    ): void {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('getTransactionManager');
        $client->expects(self::never())->method('select');
        $client->expects(self::never())->method('update');
        $this->expectException(\LogicException::class);
        (new SchemaMigrationExecutor($client))->execute(new SchemaMigration($options, $driver, $statements));
    }

    public static function transactionFailures(): iterable
    {
        yield 'begin false' => ['begin', false, 'Failed to begin transaction for schema apply'];
        yield 'begin throws' => ['begin', true, 'begin exception'];
        yield 'commit false' => ['commit', false, 'Failed to commit schema apply transaction'];
        yield 'commit throws' => ['commit', true, 'commit exception'];
    }

    /** @dataProvider transactionFailures */
    public function testTransactionFailureFinalizesExactlyOnceOutsideTheTransaction(string $phase, bool $throws, string $text): void
    {
        $cause = $throws ? new \RuntimeException($text) : false;
        $this->tx->failure[$phase] = $cause;
        $error = $this->failure();
        self::assertStringContainsString($text, $error->getMessage());
        self::assertSame($phase === 'begin' ? ['begin'] : ['begin', 'commit', 'rollback'], $this->tx->events);
        self::assertSame(0, $this->tx->getLevel());
        self::assertSame($phase === 'begin' ? [] : ['one', 'two', 'three'], $this->executed);
        self::assertSame([['running', 0], ['failed', 0]], $this->statusWrites);
        self::assertSame($text, $this->history['error']);
        if ($throws) {
            self::assertSame($cause, $error->getPrevious());
        }
    }

    public function testRetriableStatementNeedsAConfirmedRollback(): void
    {
        $this->failures['two'] = new \RuntimeException('serialization', 40001);
        $result = $this->execute();
        self::assertSame(2, $result['attempts']);
        self::assertSame(1, $this->statusReads);
        self::assertSame(['begin', 'rollback', 'begin', 'commit'], $this->tx->events);
        self::assertSame(['one', 'two', 'one', 'two', 'three'], $this->executed);
        self::assertSame([['running', 0], ['failed', 0], ['running', 0], ['success', 0]], $this->statusWrites);
        self::assertSame(0, $this->tx->getLevel());
        self::assertSame('success', $this->history['status']);
    }

    public function testRetriableBeginDoesNotRollBackAnUnopenedTransaction(): void
    {
        $this->tx->failure['begin'] = new \RuntimeException('serialization', 40001);
        $options = new SchemaOptions('apply', lockTimeoutSeconds: 0, retryAttempts: 1, retryBaseDelayMs: 20);
        $migration = new SchemaMigration($options, 'pgsql', ['one']);
        $start = hrtime(true);
        $result = (new SchemaMigrationExecutor($this->client))->execute($migration);
        self::assertGreaterThanOrEqual(20_000_000, hrtime(true) - $start);
        self::assertSame(2, $result['attempts']);
        self::assertSame(['begin', 'begin', 'commit'], $this->tx->events);
        self::assertSame(['one'], $this->executed);
        self::assertSame([['running', 0], ['failed', 0], ['running', 0], ['success', 0]], $this->statusWrites);
    }

    public function testLockTimeoutIsLocalToTheTransactionAndSetBeforeEachAttempt(): void
    {
        $this->failures['one'] = new \RuntimeException('serialization', 40001);
        $options = new SchemaOptions('apply', txScope: 'all', lockTimeoutSeconds: 7, retryAttempts: 1, retryBaseDelayMs: 0);
        $migration = new SchemaMigration($options, 'pgsql', ['one']);
        $result = (new SchemaMigrationExecutor($this->client))->execute($migration);
        $timeout = "SET LOCAL lock_timeout = '7000ms'";
        self::assertSame(2, $result['attempts']);
        self::assertSame([$timeout, 'one', $timeout, 'one'], $this->executed);
        self::assertSame(['begin', 'rollback', 'begin', 'commit'], $this->tx->events);
        self::assertSame(0, $this->tx->getLevel());
    }

    public function testCommitWithoutAConfirmedRollbackPreventsAnotherApply(): void
    {
        $cause = $this->tx->failure['commit'] = new \RuntimeException('commit not acknowledged', 40001);
        $this->tx->failure['rollback'] = false;
        $error = $this->failure();
        self::assertSame($cause, $error->getPrevious());
        self::assertSame(['begin', 'commit', 'rollback'], $this->tx->events);
        self::assertSame('unknown', $this->history['status']);
        self::assertStringContainsString('--force', $this->failure()->getMessage());
        self::assertSame(['one', 'two', 'three'], $this->executed);
    }

    public function testExistingTransactionIsNeverBorrowedForHistoryOrSql(): void
    {
        $this->tx->beginTransaction();
        self::assertStringContainsString('transaction', $this->failure()->getMessage());
        self::assertSame([], $this->executed);
        self::assertSame([], $this->statusWrites);
        self::assertSame(1, $this->tx->getLevel());
    }

    public function testNoAutomaticReplayOfPartiallyAppliedStatements(): void
    {
        $cause = $this->failures['two'] = new \RuntimeException('transient second statement', 40001);
        $error = $this->failure('none');
        self::assertSame(['one', 'two'], $this->executed);
        self::assertSame([], $this->tx->events);
        self::assertSame('failed', $this->history['status']);
        self::assertSame($cause, $error->getPrevious());
    }

    public static function failedCleanup(): iterable
    {
        yield 'rollback returned false' => [false, false];
        yield 'rollback threw' => [true, false];
        yield 'both failures' => [true, true];
    }

    /** @dataProvider failedCleanup */
    public function testUnconfirmedRollbackIsTerminalAndPreservesEveryCause(bool $throws, bool $historyFails): void
    {
        $cause = $this->failures['two'] = new \RuntimeException('original SQL failure', 40001);
        $this->tx->failure['rollback'] = $throws ? new \RuntimeException('lost connection') : false;
        if ($historyFails) {
            $this->failures['unknown'] = new \RuntimeException('log unavailable', 40001);
        }
        $error = $this->failure();
        self::assertSame(['one', 'two'], $this->executed);
        self::assertSame(['begin', 'rollback'], $this->tx->events);
        self::assertSame(0, $this->tx->getLevel());
        self::assertSame($cause, $error->getPrevious());
        $rollback = $throws ? 'Transaction rollback failed: lost connection' : 'Transaction rollback not confirmed';
        $message = 'original SQL failure | ' . $rollback;
        self::assertSame(
            'Schema apply failed: ' . $message . ($historyFails ? ' | Cannot finalize migration history: log unavailable' : ''),
            $error->getMessage()
        );
        self::assertSame([['running', 0], ['unknown', 0]], $this->statusWrites);
        if ($historyFails) {
            self::assertSame('running', $this->history['status']);
        } else {
            self::assertSame($message, $this->history['error']);
        }
    }

    public function testAnOpenTransactionAfterRollbackFailureCannotOwnTheHistoryWrite(): void
    {
        $cause = $this->failures['two'] = new \RuntimeException('bad statement', 40001);
        $this->tx->keepTransactionOpen = true;
        $error = $this->failure();
        self::assertSame($cause, $error->getPrevious());
        self::assertSame(
            'Schema apply failed: bad statement | Transaction rollback not confirmed | Cannot finalize history inside an active transaction.',
            $error->getMessage()
        );
        self::assertSame(['one', 'two'], $this->executed);
        self::assertSame(['begin', 'rollback'], $this->tx->events);
        self::assertSame(1, $this->tx->getLevel());
        self::assertSame([['running', 0]], $this->statusWrites);
    }

    public function testHistoryErrorAfterCommitNeverRerunsOrMarksCommittedSqlFailed(): void
    {
        $cause = $this->failures['success'] = new \RuntimeException('lost final status', 40001);
        $error = $this->failure();
        self::assertSame(['begin', 'commit'], $this->tx->events);
        self::assertSame(['one', 'two', 'three'], $this->executed);
        self::assertSame([['running', 0], ['success', 0]], $this->statusWrites);
        self::assertSame('running', $this->history['status']);
        self::assertSame($cause, $error->getPrevious());
        self::assertStringContainsString('lost final status', $error->getMessage());
        self::assertStringContainsString('history', $error->getMessage());
        self::assertStringContainsString('--force', $this->failure()->getMessage());
        self::assertSame(['one', 'two', 'three'], $this->executed);
        $this->execute(force: true);
        self::assertSame('success', $this->history['status']);
    }

    public static function historyFailures(): iterable
    {
        yield 'inspect' => ['prepare', 'Cannot prepare migration history'];
        yield 'insert' => ['running', 'Cannot start migration history'];
    }

    /** @dataProvider historyFailures */
    public function testHistoryErrorBeforeBeginDoesNotRunSql(string $event, string $message): void
    {
        $cause = $this->failures[$event] = new \RuntimeException('log unavailable', 40001);
        $error = $this->failure();
        self::assertSame([], $this->executed);
        self::assertSame([], $this->tx->events);
        self::assertSame($cause, $error->getPrevious());
        self::assertSame("Schema apply failed: {$message}: log unavailable", $error->getMessage());
    }

    public function testMySqlMayReportNoChangesWhenForcingAnIdenticalRunningRowWithinTheSameSecond(): void
    {
        $this->history = $this->unchanged['running'] = ['status' => 'running'];
        $migration = new SchemaMigration(new SchemaOptions('apply', force: true), 'mysql', ['one']);
        $executor = new SchemaMigrationExecutor($this->client);
        self::assertSame(1, $executor->execute($migration)['attempts']);
        self::assertSame(['one'], $this->executed);
        self::assertSame('success', $this->history['status']);
        self::assertSame(2, $this->statusReads);
        self::assertSame([], $this->tx->events);
    }

    public static function competingClaims(): iterable
    {
        yield 'retry of a failed row' => ['pgsql', 'failed', false];
        yield 'PostgreSQL counts matched rows' => ['pgsql', 'running', true];
        yield 'MySQL would have changed the status' => ['mysql', 'failed', true];
    }

    /** @dataProvider competingClaims */
    public function testACompetingClaimCannotSilentlyStartAnotherAttempt(string $driver, string $previous, bool $force): void
    {
        $this->history = ['status' => $previous];
        $this->unchanged['running'] = ['status' => 'running'];
        $migration = new SchemaMigration(new SchemaOptions('apply', force: $force), $driver, ['one']);
        try {
            (new SchemaMigrationExecutor($this->client))->execute($migration);
            self::fail('A zero row count must reject the stale claim.');
        } catch (ToolException $failure) {
            self::assertSame(ToolException::EXIT_DB, $failure->exitCode());
            self::assertStringContainsString('history changed', $failure->getMessage());
        }
        self::assertSame(1, $this->statusReads);
        self::assertSame([], $this->executed);
        self::assertSame([], $this->tx->events);
    }

    public function testFailedOrUnconfirmedRollbackDoesNotReactivateASuccessfulMigration(): void
    {
        $this->history = ['status' => 'success', 'success_id' => 'first'];
        $this->opposite = ['status' => 'failed'];
        self::assertNull($this->execute());
        foreach (['running', 'unknown'] as $status) {
            $this->opposite = ['status' => $status];
            self::assertStringContainsString($status, $this->failure()->getMessage());
        }
        self::assertSame([], $this->executed);
        self::assertSame([], $this->statusWrites);
    }

    public function testOnlyTheInverseOfTheObservedSuccessCanReactivateIt(): void
    {
        $this->history = ['status' => 'success', 'success_id' => 'first'];
        $this->opposite = ['status' => 'success', 'success_id' => 'second', 'reverses_id' => 'first'];
        self::assertSame('success', $this->execute()['status']);
        $third = $this->history['success_id'];
        self::assertNotSame('first', $third);
        self::assertSame('second', $this->history['reverses_id']);
        self::assertNull($this->execute());

        // The same rollback SQL was later used with a different forward migration.
        $this->opposite = ['status' => 'success', 'success_id' => 'another', 'reverses_id' => 'unrelated'];
        self::assertStringContainsString('--force', $this->failure()->getMessage());
        self::assertSame(['one', 'two', 'three'], $this->executed);
    }

    public function testUnlinkedLegacySuccessesRequireReviewBeforeRunningEitherDirection(): void
    {
        $this->history = ['status' => 'SUCCESS'];
        $this->opposite = ['status' => 'success'];
        self::assertStringContainsString('order', $this->failure()->getMessage());
        self::assertSame([], $this->executed);
        self::assertSame([], $this->statusWrites);
        self::assertSame('success', $this->execute(force: true)['status']);
        self::assertNotEmpty($this->history['reverses_id']);
        self::assertNull($this->execute());
    }

    public function testMissingFinalRowDoesNotTriggerRollbackOrReplay(): void
    {
        $this->unchanged['success'] = [];
        self::assertStringContainsString('Missing running migration', $this->failure()->getMessage());
        self::assertSame(['begin', 'commit'], $this->tx->events);
        self::assertSame(['one', 'two', 'three'], $this->executed);
    }

    public function testAfterCommitFailureReportsCommittedSqlAndSkipsTheNextRun(): void
    {
        $this->tx->failure['commit'] = new AfterCommitException(new \RuntimeException('callback failed', 40001));
        self::assertStringContainsString('callback failed', $this->failure()->getMessage());
        self::assertSame(['begin', 'commit'], $this->tx->events);
        self::assertSame([['running', 0], ['success', 0]], $this->statusWrites);
        self::assertNull($this->execute());
    }

    public function testAfterCommitAndHistoryFailuresKeepTheCallbackCauseWithoutReplayingSql(): void
    {
        $cause = $this->tx->failure['commit'] = new AfterCommitException(new \RuntimeException('callback failed', 40001));
        $this->failures['success'] = new \RuntimeException('log unavailable', 40001);
        $error = $this->failure();
        self::assertSame('Schema apply failed: ' . $cause->getMessage() . ' | Cannot finalize migration history: log unavailable',
            $error->getMessage());
        self::assertSame($cause, $error->getPrevious());
        self::assertSame(['begin', 'commit'], $this->tx->events);
        self::assertSame('running', $this->history['status']);
        self::assertStringContainsString('--force', $this->failure()->getMessage());
    }

    public function testFailedFinalWriteAfterContinueOnErrorKeepsAllSqlErrors(): void
    {
        $cause = $this->failures['one'] = new \RuntimeException('first');
        $this->failures['three'] = new \RuntimeException('third');
        $this->failures['failed'] = new \RuntimeException('log failure');
        try {
            $this->execute('none', retry: 0, stop: false);
            self::fail('Expected a history error');
        } catch (ToolException $error) {
            self::assertSame($cause, $error->getPrevious());
            self::assertStringContainsString("#1 first\n#3 third", $error->getMessage());
            self::assertStringContainsString('log failure', $error->getMessage());
            self::assertSame(['one', 'two', 'three'], $this->executed);
        }
    }

    public function testFailureWhileRecordingFailureDoesNotReplaceTheOriginalOrCauseARetry(): void
    {
        $cause = $this->failures['two'] = new \RuntimeException('bad statement');
        $this->failures['failed'] = new \RuntimeException('history unavailable', 40001);
        $error = $this->failure();
        self::assertSame(['one', 'two'], $this->executed);
        self::assertSame(['begin', 'rollback'], $this->tx->events);
        self::assertSame($cause, $error->getPrevious());
        self::assertStringContainsString('bad statement', $error->getMessage());
        self::assertStringContainsString('history unavailable', $error->getMessage());
    }
}

final class SchemaTestTransaction extends RecordingTransactionExecutor
{
    public array $failure = [];
    public bool $keepTransactionOpen = false;

    public function beginTransaction(): bool
    {
        return $this->pass('begin') && parent::beginTransaction();
    }

    public function commit(): bool
    {
        if (($this->failure['commit'] ?? null) instanceof AfterCommitException) {
            parent::commit();
            throw $this->failure['commit'];
        }
        return $this->pass('commit') && parent::commit();
    }

    public function rollBack(): bool
    {
        if ($this->keepTransactionOpen) {
            $this->events[] = 'rollback';
            return false;
        }
        // The library unwinds the logical scope even when PDO cannot confirm rollback.
        return parent::rollBack() && $this->pass('rollback');
    }

    private function pass(string $phase): bool
    {
        if (!array_key_exists($phase, $this->failure)) {
            return true;
        }
        $failure = $this->failure[$phase];
        unset($this->failure[$phase]);
        if ($phase !== 'rollback') {
            $this->events[] = $phase;
        }
        if ($failure instanceof \Throwable) {
            throw $failure;
        }
        return false;
    }
}
