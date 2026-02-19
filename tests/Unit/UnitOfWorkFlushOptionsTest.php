<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\FastPathWriteGraphMapper;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkFlushOptionsTest extends TestCase
{
    public function testJoinExistingSkipsTransactionEnvelopeWhenOuterTransactionExists(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 1);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(1);
        $uow->persist($entity);
        $uow->flush(FlushOptions::joinExisting());

        $this->assertSame([], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testJoinExistingFallsBackToPerFlushWhenNoOuterTransaction(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(2);
        $uow->persist($entity);
        $uow->flush(FlushOptions::joinExisting());

        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testNoTransactionFlushSkipsTransactionEnvelope(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(3);
        $uow->persist($entity);
        $uow->flush(FlushOptions::withoutTransaction());

        $this->assertSame([], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testTransactionalWrapsOperationAndFlushInSingleTransaction(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(4);
        $result = $uow->transactional(static function (UnitOfWork $inner) use ($entity): string {
            $inner->persist($entity);
            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testTransactionalRollsBackOnError(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        try {
            $uow->transactional(static function (UnitOfWork $inner): void {
                $inner->persist(new FlushOptionsEntity(5));
                throw new \RuntimeException('boom');
            });
            self::fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['begin', 'rollback'], $tx->events);
        $this->assertSame([], $mapper->updated);
    }

    public function testFlushEveryFlushesOnlyAtThreshold(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entityA = new FlushOptionsEntity(6);
        $entityB = new FlushOptionsEntity(7);

        $uow->persist($entityA);
        $this->assertFalse($uow->flushEvery(2));
        $this->assertSame([], $tx->events);
        $this->assertSame([], $mapper->updated);

        $uow->persist($entityB);
        $this->assertTrue($uow->flushEvery(2));
        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entityA, $entityB], $mapper->updated);
        $this->assertSame(0, $uow->pendingCount());
    }

    public function testFlushPendingFlushesResidualQueueOnlyOnce(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(8);
        $uow->persist($entity);

        $this->assertTrue($uow->flushPending());
        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entity], $mapper->updated);

        $this->assertFalse($uow->flushPending());
        $this->assertSame(['begin', 'commit'], $tx->events);
    }

    public function testFlushEveryRejectsNonPositiveBatchSize(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('batchSize must be >= 1');
        $uow->flushEvery(0);
    }

    public function testFastSingleStatementSkipsTransactionWhenGuardsPass(): void
    {
        $mapper = new FlushOptionsMapper();
        $mapper->enableFastPathFor(FastPathWriteGraphMapper::OP_UPDATE);
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(9);
        $uow->persist($entity);
        $uow->flush(FlushOptions::fastSingleStatement());

        $this->assertSame([], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testFastSingleStatementFallsBackWhenMapperDoesNotSupportFastPath(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(10);
        $uow->persist($entity);
        $uow->flush(FlushOptions::fastSingleStatement());

        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testFastSingleStatementFallsBackWhenQueueHasMultipleOperations(): void
    {
        $mapper = new FlushOptionsMapper();
        $mapper->enableFastPathFor(FastPathWriteGraphMapper::OP_UPDATE);
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entityA = new FlushOptionsEntity(11);
        $entityB = new FlushOptionsEntity(12);
        $uow->persist($entityA);
        $uow->persist($entityB);
        $uow->flush(FlushOptions::fastSingleStatement());

        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entityA, $entityB], $mapper->updated);
    }

    public function testFastSingleStatementFallsBackInsideOuterTransactionLevel(): void
    {
        $mapper = new FlushOptionsMapper();
        $mapper->enableFastPathFor(FastPathWriteGraphMapper::OP_UPDATE);
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new FlushOptionsTransactionExecutor(initialLevel: 1);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(13);
        $uow->persist($entity);
        $uow->flush(FlushOptions::fastSingleStatement());

        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }
}

final class FlushOptionsEntity
{
    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class FlushOptionsMapper implements WriteGraphMapper, FastPathWriteGraphMapper
{
    /** @var object[] */
    public array $updated = [];
    /** @var array<string, bool> */
    private array $fastPathOps = [];

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): void
    {
        $this->updated[] = $entity;
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(string $relation, iterable $items): void {}

    public function removeOrphansByOwner(string $relation, object $owner): void {}

    public function extractId(object $entity): mixed
    {
        return $entity instanceof FlushOptionsEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return FlushOptionsEntity::class;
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

final class FlushOptionsTransactionExecutor implements TransactionExecutor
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
