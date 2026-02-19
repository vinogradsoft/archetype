<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\SharedSnapshotMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkBulkRoutingTest extends TestCase
{
    public function testPersistAllFallsBackToManagedBatchesWhenBulkIsNotUsed(): void
    {
        $snapshotMap = new SharedSnapshotMap();
        $mapper = new BulkRouteTestMapper();
        $registry = new MapperRegistry([BulkRouteEntity::class => $mapper], new SharedIdentityMap(), $snapshotMap);
        $tx = new BulkRouteTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $uow->persistAll(
            [new BulkRouteEntity(1), new BulkRouteEntity(2), new BulkRouteEntity(3)],
            bulkOperation: null,
            bulkThreshold: 10,
            flushEvery: 2
        );

        $this->assertCount(3, $mapper->updated);
        $this->assertSame(['begin', 'commit', 'begin', 'commit'], $tx->events);
    }

    public function testPersistAllUsesBulkOperationAtThreshold(): void
    {
        $snapshotMap = new SharedSnapshotMap();
        $mapper = new BulkRouteTestMapper();
        $registry = new MapperRegistry([BulkRouteEntity::class => $mapper], new SharedIdentityMap(), $snapshotMap);
        $tx = new BulkRouteTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $received = [];
        $calls = 0;
        $uow->persistAll(
            [new BulkRouteEntity(10), new BulkRouteEntity(11)],
            static function (array $entities) use (&$received, &$calls): void {
                $received = $entities;
                $calls++;
            },
            bulkThreshold: 2,
            flushEvery: 1
        );

        $this->assertSame(1, $calls);
        $this->assertCount(2, $received);
        $this->assertSame([], $mapper->updated);
        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertNotNull($snapshotMap->get(BulkRouteEntity::class, '10'));
        $this->assertNotNull($snapshotMap->get(BulkRouteEntity::class, '11'));
    }

    public function testPersistAllCanRunBulkWithoutTransactionEnvelope(): void
    {
        $snapshotMap = new SharedSnapshotMap();
        $mapper = new BulkRouteTestMapper();
        $registry = new MapperRegistry([BulkRouteEntity::class => $mapper], new SharedIdentityMap(), $snapshotMap);
        $tx = new BulkRouteTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $calls = 0;
        $uow->persistAll(
            [new BulkRouteEntity(20)],
            static function (array $_) use (&$calls): void {
                $calls++;
            },
            bulkThreshold: 1,
            flushEvery: 1,
            flushOptions: FlushOptions::withoutTransaction()
        );

        $this->assertSame(1, $calls);
        $this->assertSame([], $tx->events);
    }

    public function testRemoveAllUsesBulkOperationAndEvictsSnapshots(): void
    {
        $snapshotMap = new SharedSnapshotMap();
        $mapper = new BulkRouteTestMapper();
        $registry = new MapperRegistry([BulkRouteEntity::class => $mapper], new SharedIdentityMap(), $snapshotMap);
        $tx = new BulkRouteTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $entity = new BulkRouteEntity(30);
        $uow->snapshot($entity);
        $this->assertNotNull($snapshotMap->get(BulkRouteEntity::class, '30'));

        $calls = 0;
        $uow->removeAll(
            [$entity],
            static function (array $_) use (&$calls): void {
                $calls++;
            },
            bulkThreshold: 1,
            flushEvery: 1
        );

        $this->assertSame(1, $calls);
        $this->assertSame([], $mapper->deleted);
        $this->assertSame(['begin', 'commit'], $tx->events);
        $this->assertNull($snapshotMap->get(BulkRouteEntity::class, '30'));
    }

    public function testPersistAllRejectsInvalidThreshold(): void
    {
        $snapshotMap = new SharedSnapshotMap();
        $mapper = new BulkRouteTestMapper();
        $registry = new MapperRegistry([BulkRouteEntity::class => $mapper], new SharedIdentityMap(), $snapshotMap);
        $tx = new BulkRouteTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('bulkThreshold must be >= 1');
        $uow->persistAll([new BulkRouteEntity(99)], null, 0);
    }

    public function testRemoveAllRejectsInvalidFlushEvery(): void
    {
        $snapshotMap = new SharedSnapshotMap();
        $mapper = new BulkRouteTestMapper();
        $registry = new MapperRegistry([BulkRouteEntity::class => $mapper], new SharedIdentityMap(), $snapshotMap);
        $tx = new BulkRouteTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('flushEvery must be >= 1');
        $uow->removeAll([new BulkRouteEntity(99)], null, 1, 0);
    }
}

final class BulkRouteEntity
{
    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class BulkRouteTestMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $updated = [];
    /** @var object[] */
    public array $deleted = [];

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): void
    {
        $this->updated[] = $entity;
    }

    public function deleteGraph(object $entity): void
    {
        $this->deleted[] = $entity;
    }

    public function removeOrphans(string $relation, iterable $items): void {}

    public function removeOrphansByOwner(string $relation, object $owner): void {}

    public function extractId(object $entity): mixed
    {
        return $entity instanceof BulkRouteEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return BulkRouteEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'error';
    }

    public function snapshotEntity(object $entity): array
    {
        return ['id' => $this->extractId($entity)];
    }

    public function supportsFieldUpdate(object $entity): bool
    {
        return false;
    }

    public function updateFieldsAllowlist(object $entity): ?array
    {
        return null;
    }
}

final class BulkRouteTransactionExecutor implements TransactionExecutor
{
    /** @var string[] */
    public array $events = [];
    private int $level = 0;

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
