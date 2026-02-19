<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\FastPathWriteGraphMapper;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkRetryPolicyTest extends TestCase
{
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
        $tx = new RetryTestTransactionExecutor();
        $policy = RetryPolicy::forDeadlocks(maxRetries: 1, baseDelayMs: 0, maxDelayMs: 0, jitter: 0.0);

        $uow = new UnitOfWork($registry, $tx, $policy);

        $entity = new RetryEntity(1);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame(2, $mapper->updateCalls);
        $this->assertSame(['begin', 'rollback', 'begin', 'commit'], $tx->events);
        $this->assertSame(['lastFlushRetries' => 1, 'totalRetries' => 1], $uow->retryStats());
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
        $tx = new RetryTestTransactionExecutor();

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
        $tx = new RetryTestTransactionExecutor();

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
        $tx = new RetryTestTransactionExecutor();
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
        $tx = new RetryTestTransactionExecutor();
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
        $tx = new RetryTestTransactionExecutor(initialLevel: 1);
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
        $tx = new RetryTestTransactionExecutor(initialLevel: 0);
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
        $tx = new RetryTestTransactionExecutor();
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
        $tx = new RetryTestTransactionExecutor();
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

    public function updateGraph(object $entity, ?array $fields = null): void
    {
        $this->updateCalls++;
        ($this->onUpdate)($this->updateCalls);
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(string $relation, iterable $items): void {}

    public function removeOrphansByOwner(string $relation, object $owner): void {}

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

final class RetryTestTransactionExecutor implements TransactionExecutor
{
    /** @var string[] */
    public array $events = [];
    private int $level;

    public function __construct(int $initialLevel = 0)
    {
        $this->level = $initialLevel;
    }

    public function beginTransaction(): bool
    {
        $this->events[] = 'begin';
        $this->level++;
        return true;
    }

    public function commit(): bool
    {
        $this->events[] = 'commit';
        if ($this->level > 0) {
            $this->level--;
        }
        return true;
    }

    public function rollBack(): bool
    {
        $this->events[] = 'rollback';
        $this->level = 0;
        return true;
    }

    public function getName(): string
    {
        return 'test';
    }

    public function getLevel(): int
    {
        return $this->level;
    }
}
