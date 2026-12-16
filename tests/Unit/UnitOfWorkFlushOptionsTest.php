<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\FastPathWriteGraphMapper;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\SharedSnapshotMap;
use Archetype\Mapper\SnapshotAware;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class UnitOfWorkFlushOptionsTest extends TestCase
{
    public function testEmptyFlushNeverOpensATransactionOrSavepoint(): void
    {
        foreach ([0, 1] as $level) {
            $tx = new RecordingTransactionExecutor(initialLevel: $level);
            $uow = new UnitOfWork(new MapperRegistry(), $tx);

            $uow->flush();
            $uow->flush(FlushOptions::joinExisting());
            $uow->flush(FlushOptions::withoutTransaction());
            $uow->flush(FlushOptions::fastSingleStatement());

            self::assertSame([], $tx->events);
            self::assertSame($level, $tx->getLevel());
        }
    }

    public function testExplicitTransactionStillCommitsWithoutPendingWrites(): void
    {
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork(new MapperRegistry(), $tx);

        self::assertSame(1, $uow->transactional(static fn() => $tx->getLevel()));
        self::assertSame(['begin', 'commit'], $tx->events);
    }

    public function testJoinExistingSkipsTransactionEnvelopeWhenOuterTransactionExists(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor(initialLevel: 1);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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

    public function testFailedBeginPreventsWritesAndPreservesTheQueue(): void
    {
        $mapper = new FlushOptionsMapper();
        $tx = $this->createMock(TransactionExecutor::class);
        $tx->expects(self::once())->method('beginTransaction')->willReturn(false);
        $tx->expects(self::never())->method('commit');
        $tx->expects(self::never())->method('rollBack');
        $work = new UnitOfWork(new MapperRegistry([FlushOptionsEntity::class => $mapper]), $tx);
        $work->persist(new FlushOptionsEntity(1));

        try {
            $work->flush();
            self::fail('Expected transaction start to fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to begin transaction', $e->getMessage());
        }
        self::assertSame([], $mapper->updated);
        self::assertSame(1, $work->pendingCount());
    }

    public function testFailedCommitRollsBackAndPreservesTheQueue(): void
    {
        $mapper = new FlushOptionsMapper();
        $tx = $this->getMockBuilder(RecordingTransactionExecutor::class)->onlyMethods(['commit'])->getMock();
        $tx->expects(self::once())->method('commit')->willReturn(false);
        $work = new UnitOfWork(new MapperRegistry([FlushOptionsEntity::class => $mapper]), $tx);
        $entity = new FlushOptionsEntity(1);
        $work->persist($entity);

        try {
            $work->flush();
            self::fail('Expected commit to fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('Failed to commit transaction', $e->getMessage());
        }
        self::assertSame(['begin', 'rollback'], $tx->events);
        self::assertSame([$entity], $mapper->updated);
        self::assertSame(1, $work->pendingCount());
    }

    public function testFlushEveryFlushesOnlyAtThreshold(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);

        $entity = new FlushOptionsEntity(9);
        $uow->persist($entity);
        $uow->flush(FlushOptions::fastSingleStatement());

        $this->assertSame([], $tx->events);
        $this->assertSame([$entity], $mapper->updated);
    }

    public function testFastSingleStatementMergesOnlyTheWrittenSnapshotFields(): void
    {
        $mapper = new FlushOptionsMapper();
        $mapper->enableFastPathFor(FastPathWriteGraphMapper::OP_UPDATE);
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper]);
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
        $uow = new UnitOfWork($registry, $tx);
        $entity = new FlushOptionsEntity(5);
        $uow->snapshot($entity);
        $entity->label = null;
        $entity->active = false;
        $uow->markDirty($entity, ['label']);
        $uow->flush(FlushOptions::fastSingleStatement());
        $store = $registry->getSnapshotMap();
        self::assertSame(['label' => null, 'active' => true], $store->get($entity::class, '5'));
        $uow->markDirty($entity);
        $uow->flush(FlushOptions::fastSingleStatement());
        self::assertSame(['label' => null, 'active' => false], $store->get($entity::class, '5'));
        self::assertSame([$entity, $entity], $mapper->updated);
        self::assertSame([], $tx->events);
    }

    public function testFastSingleStatementFallsBackWhenMapperDoesNotSupportFastPath(): void
    {
        $mapper = new FlushOptionsMapper();
        $registry = new MapperRegistry([FlushOptionsEntity::class => $mapper], new SharedIdentityMap());
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 0);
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
        $tx = new RecordingTransactionExecutor(initialLevel: 1);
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
    public ?string $label = 'original';
    public bool $active = true;

    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class FlushOptionsMapper implements WriteGraphMapper, FastPathWriteGraphMapper, SnapshotAware
{
    private SharedSnapshotMap $snapshots;
    /** @var object[] */
    public array $updated = [];
    /** @var array<string, bool> */
    private array $fastPathOps = [];

    public function setSnapshotMap(SharedSnapshotMap $snapshotMap): void
    {
        $this->snapshots = $snapshotMap;
    }

    public function insertGraph(object $entity): void
    {
        $this->snapshots->put(
            $entity::class, (string)$this->extractId($entity), $this->snapshotEntity($entity), writtenEntity: $entity
        );
    }

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        $this->updated[] = $entity;
        $this->snapshots->put(
            $entity::class, (string)$this->extractId($entity), $this->snapshotEntity($entity), $fields, writtenEntity: $entity
        );
        return $fields;
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(object $owner, string $relation, iterable $items): void {}

    public function removeOrphansByOwner(object $owner, string $relation): void {}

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
        return ['label' => $entity->label, 'active' => $entity->active];
    }

    public function supportsFieldUpdate(object $entity): bool
    {
        return true;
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
