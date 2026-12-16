<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AfterRollbackException;
use Archetype\Database\PdoTransactionExecutor;
use Archetype\Database\RetryPolicy;
use Archetype\Mapper\FastPathWriteGraphMapper;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class UnitOfWorkRetryPolicyTest extends TestCase
{
    /** @requires extension pdo_sqlite */
    public function testFailedStateRestorationStopsRetryAfterDatabaseRollback(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE attempts (id INTEGER PRIMARY KEY)');
        $tx = new PdoTransactionExecutor('test', $pdo);
        $problem = new \PDOException('serialization failure', 40001);
        $restore = new \LogicException('setter refused previous key');
        $mapper = new RetryTestMapper(static function (int $calls) use ($tx, $pdo, $restore, $problem): void {
            $pdo->exec('INSERT INTO attempts VALUES (1)');
            if ($calls === 1) {
                $tx->addAfterRollbackCallback(static fn() => throw $restore);
                throw $problem;
            }
        });
        $work = new UnitOfWork(new MapperRegistry([RetryEntity::class => $mapper]), $tx);
        $work->persist(new RetryEntity(1));
        try {
            $work->flush();
            self::fail('Retrying an incompletely restored object could write the wrong row.');
        } catch (AfterRollbackException $error) {
            self::assertSame($problem, $error->getPrevious());
            self::assertSame($restore, $error->callbackFailure);
            self::assertFalse(RetryPolicy::forDeadlocks()->shouldRetry(new \RuntimeException('wrapped', 0, $error), 0));
        }
        self::assertFalse($pdo->inTransaction());
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM attempts')->fetchColumn());
        self::assertSame(1, $mapper->updateCalls);
        self::assertSame(0, $work->retryStats()['lastFlushRetries']);
    }

    public function testNestedFlushCannotRetryOutsideTheCallersTransaction(): void
    {
        $failure = new \PDOException('serialization failure', 40001);
        $mapper = new RetryTestMapper(static function (int $calls) use ($failure): void {
            if ($calls === 1) {
                throw $failure;
            }
        });
        $tx = new RecordingTransactionExecutor(initialLevel: 1);
        $work = new UnitOfWork(new MapperRegistry([RetryEntity::class => $mapper]), $tx);
        $work->persist(new RetryEntity(1));
        try {
            $work->flush();
            self::fail('An outer rollback must stop the retry loop.');
        } catch (\PDOException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(0, $tx->getLevel());
        self::assertSame(['begin', 'rollback'], $tx->events);
        self::assertSame(1, $work->pendingCount());
        self::assertSame(0, $work->retryStats()['lastFlushRetries']);
    }

    public function testSerializationFailureAtCommitRetriesTheEntireBatch(): void
    {
        $mapper = new RetryTestMapper();
        $tx = new class extends RecordingTransactionExecutor {
            private bool $fail = true;

            #[\Override]
            public function commit(): bool
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new \PDOException('serialization failure', 40001);
                }
                return parent::commit();
            }
        };
        $work = new UnitOfWork(new MapperRegistry([RetryEntity::class => $mapper]), $tx);
        $work->persist(new RetryEntity(1));
        $work->persist(new RetryEntity(2));
        $work->flush();

        self::assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        self::assertSame(4, $mapper->updateCalls);
        self::assertSame(0, $work->pendingCount());
        self::assertSame(1, $work->retryStats()['lastFlushRetries']);
    }

    public function testRollbackExceptionRetainsTheOriginalFailureAndStopsRetry(): void
    {
        $cause = new \PDOException('serialization failure', 40001);
        $mapper = new RetryTestMapper(static fn() => throw $cause);
        $tx = $this->getMockBuilder(RecordingTransactionExecutor::class)->onlyMethods(['rollBack'])->getMock();
        $tx->expects(self::once())->method('rollBack')->willThrowException(new \RuntimeException('lost connection'));
        $work = new UnitOfWork(new MapperRegistry([RetryEntity::class => $mapper]), $tx);
        $work->persist(new RetryEntity(1));
        try {
            $work->flush();
            self::fail('Rollback failed.');
        } catch (\RuntimeException $error) {
            self::assertSame($cause, $error->getPrevious());
            self::assertStringContainsString('lost connection', $error->getMessage());
        }
        self::assertSame(['begin'], $tx->events);
        self::assertSame(1, $mapper->updateCalls);
        self::assertSame(0, $work->retryStats()['lastFlushRetries']);
    }

    public function testRetriesOnSerializationFailureWithExplicitPolicy(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('serialization failure', 0);
                $ex->errorInfo = ['40001', null, 'serialization failure'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();
        $policy = RetryPolicy::forDeadlocks(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0);

        $uow = new UnitOfWork($registry, $tx, $policy);

        $entity = new RetryEntity(1);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame(2, $mapper->updateCalls);
        $this->assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        $this->assertSame(['lastFlushRetries' => 1, 'totalRetries' => 1], $uow->retryStats());

        $uow->flush();
        self::assertSame(['lastFlushRetries' => 0, 'totalRetries' => 1], $uow->retryStats());
        self::assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
    }

    public function testRetriesOnPostgresDeadlockCodeWithDefaultPolicy(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock detected', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock detected'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();

        // No explicit policy: UnitOfWork default retry policy should still retry once.
        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(2);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame(2, $mapper->updateCalls);
        $this->assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        $this->assertSame(['lastFlushRetries' => 1, 'totalRetries' => 1], $uow->retryStats());
    }

    public function testRetriesOnMySqlDeadlockDriverCodeWithDefaultPolicy(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock found when trying to get lock', 0);
                $ex->errorInfo = ['HY000', 1213, 'deadlock found when trying to get lock'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();

        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(3);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame(2, $mapper->updateCalls);
        $this->assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        $this->assertSame(['lastFlushRetries' => 1, 'totalRetries' => 1], $uow->retryStats());
    }

    public function testRetryStatsCanBeReset(): void
    {
        $mapper = new RetryTestMapper();
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $uow->resetRetryStats();

        $this->assertSame(['lastFlushRetries' => 0, 'totalRetries' => 0], $uow->retryStats());
    }

    public function testNoTransactionScopeDoesNotRetryRetriableError(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock detected', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock detected'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(4);
        $uow->persist($entity);

        try {
            $uow->flush(FlushOptions::withoutTransaction());
            self::fail('Expected PDOException was not thrown.');
        } catch (\PDOException $e) {
            $this->assertSame('40P01', (string)($e->errorInfo[0] ?? ''));
        }

        $this->assertSame(1, $mapper->updateCalls);
        $this->assertSame([], $tx->events);
        $this->assertSame(['lastFlushRetries' => 0, 'totalRetries' => 0], $uow->retryStats());
    }

    public function testJoinExistingWithOuterTransactionDoesNotRetryRetriableError(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock detected', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock detected'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor(initialLevel: 1);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(5);
        $uow->persist($entity);

        try {
            $uow->flush(FlushOptions::joinExisting());
            self::fail('Expected PDOException was not thrown.');
        } catch (\PDOException $e) {
            $this->assertSame('40P01', (string)($e->errorInfo[0] ?? ''));
        }

        $this->assertSame(1, $mapper->updateCalls);
        $this->assertSame([], $tx->events);
        $this->assertSame(['lastFlushRetries' => 0, 'totalRetries' => 0], $uow->retryStats());
    }

    public function testJoinExistingWithoutOuterTransactionKeepsRetryEnvelope(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock detected', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock detected'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(6);
        $uow->persist($entity);
        $uow->flush(FlushOptions::joinExisting());

        $this->assertSame(2, $mapper->updateCalls);
        $this->assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        $this->assertSame(['lastFlushRetries' => 1, 'totalRetries' => 1], $uow->retryStats());
    }

    public function testFastSingleStatementWithOptInMapperDoesNotRetry(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock detected', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock detected'];
                throw $ex;
            }
        });
        $mapper->enableFastPathFor(FastPathWriteGraphMapper::OP_UPDATE);
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(7);
        $uow->persist($entity);

        try {
            $uow->flush(FlushOptions::fastSingleStatement());
            self::fail('Expected PDOException was not thrown.');
        } catch (\PDOException $e) {
            $this->assertSame('40P01', (string)($e->errorInfo[0] ?? ''));
        }

        $this->assertSame(1, $mapper->updateCalls);
        $this->assertSame([], $tx->events);
        $this->assertSame(['lastFlushRetries' => 0, 'totalRetries' => 0], $uow->retryStats());
    }

    public function testFastSingleStatementFallbackKeepsRetryEnvelopeWhenMapperNotOptIn(): void
    {
        $mapper = new RetryTestMapper(static function (int $updateCalls): void {
            if ($updateCalls === 1) {
                $ex = new \PDOException('deadlock detected', 0);
                $ex->errorInfo = ['40P01', null, 'deadlock detected'];
                throw $ex;
            }
        });
        $registry = new MapperRegistry([RetryEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $entity = new RetryEntity(8);
        $uow->persist($entity);
        $uow->flush(FlushOptions::fastSingleStatement());

        $this->assertSame(2, $mapper->updateCalls);
        $this->assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        $this->assertSame(['lastFlushRetries' => 1, 'totalRetries' => 1], $uow->retryStats());
    }
}

final class RetryEntity
{
    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class RetryTestMapper implements WriteGraphMapper, FastPathWriteGraphMapper
{
    public int $updateCalls = 0;
    /** @var array<string, bool> */
    private array $fastPathOps = [];

    /** @var \Closure(int):void */
    private \Closure $onUpdate;

    public function __construct(?callable $onUpdate = null)
    {
        $this->onUpdate = $onUpdate instanceof \Closure
            ? $onUpdate
            : \Closure::fromCallable($onUpdate ?? static function (int $_): void {
            });
    }

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        $this->updateCalls++;
        ($this->onUpdate)($this->updateCalls);
        return $fields;
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(object $owner, string $relation, iterable $items): void {}

    public function removeOrphansByOwner(object $owner, string $relation): void {}

    public function extractId(object $entity): mixed
    {
        return $entity instanceof RetryEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return RetryEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'error';
    }

    public function snapshotEntity(object $entity): array
    {
        return [];
    }

    public function supportsFieldUpdate(object $entity): bool
    {
        return false;
    }

    public function updateFieldsAllowlist(object $entity): ?array
    {
        return null;
    }

    public function enableFastPathFor(string $operation): void
    {
        $this->fastPathOps[$operation] = true;
    }

    public function supportsSingleStatementFastPath(object $entity, string $operation, ?array $fields = null): bool
    {
        return $this->fastPathOps[$operation] ?? false;
    }
}
