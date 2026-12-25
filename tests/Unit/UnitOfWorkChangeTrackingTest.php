<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\ManagedMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class UnitOfWorkChangeTrackingTest extends TestCase
{
    public static function queuedOperations(): iterable
    {
        yield 'insert' => ['add'];
        yield 'update' => ['persist'];
        yield 'explicit fields' => ['markDirty'];
        yield 'delete' => ['remove'];
        yield 'orphans' => ['removeOrphans'];
        yield 'orphans by owner' => ['removeOrphansByOwner'];
    }

    /** @dataProvider queuedOperations */
    public function testFlushRequiresAWriterForEveryQueuedOperationBeforeBeginning(string $operation): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new class([TestTrackedEntity::class => $mapper]) extends MapperRegistry {
            public bool $registered = true;

            public function getWriteMapper(string $class, bool $required = true): ?WriteGraphMapper
            {
                return $this->registered ? parent::getWriteMapper($class, $required)
                    : (new MapperRegistry())->getWriteMapper($class, $required);
            }
        };
        $tx = new RecordingTransactionExecutor();
        $work = new UnitOfWork($registry, $tx);
        $entity = new TestTrackedEntity(1, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '1', $entity);
        $work->snapshot($entity);
        match ($operation) {
            'markDirty' => $work->markDirty($entity, ['name']),
            'removeOrphans' => $work->removeOrphans($entity, 'children', [new TestTrackedEntity(2, 'child')]),
            'removeOrphansByOwner' => $work->removeOrphansByOwner($entity, 'children'),
            default => $work->{$operation}($entity),
        };
        $registry->registered = false;
        try {
            $work->flush();
            self::fail('Flush accepted an operation without a registered mapper.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString(TestTrackedEntity::class, $error->getMessage());
            self::assertStringContainsString('not registered', $error->getMessage());
        }
        self::assertSame([], $tx->events);
        self::assertSame(1, $work->pendingCount());
        $registry->registered = true;
        $work->flush();
        self::assertSame(0, $work->pendingCount());
    }

    public function testMarkDirtySkipsUpdateWhenSnapshotUnchanged(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(1, 'alpha');
        $uow->snapshot($entity);
        $mapper->typeReads = 0;
        $uow->markDirty($entity);
        self::assertSame(1, $mapper->typeReads);
        $uow->flush();

        $this->assertSame([], $mapper->updatedGraphCalls);
    }

    public function testMarkDirtyRegistersUpdateWhenSnapshotChanged(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(2, 'alpha');
        $uow->snapshot($entity);
        $entity->setName('beta');
        $uow->markDirty($entity);
        $uow->flush();

        $this->assertCount(1, $mapper->updatedGraphCalls);
        $this->assertSame($entity, $mapper->updatedGraphCalls[0][0]);
        $this->assertSame(['name' => true], $mapper->updatedGraphCalls[0][1]);
    }

    public function testMarkDirtyWithExplicitFieldsAlwaysRegistersUpdate(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(3, 'alpha');
        $uow->markDirty($entity, ['name']);
        $uow->flush();

        $this->assertCount(1, $mapper->updatedGraphCalls);
        $this->assertSame($entity, $mapper->updatedGraphCalls[0][0]);
        $this->assertSame(['name' => true], $mapper->updatedGraphCalls[0][1]);
    }

    public function testMarkDirtyFieldsRequiresMapperSupport(): void
    {
        $mapper = new TestChangeTrackingMapperWithoutFields();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(4, 'alpha');
        $uow->markDirty($entity, ['name']);

        $this->expectException(\RuntimeException::class);
        $uow->flush();
    }

    public function testMarkDirtyUsesFullUpdateWhenFieldsUnsupported(): void
    {
        $mapper = new TestChangeTrackingMapperWithoutFields();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(5, 'alpha');
        $uow->snapshot($entity);
        $entity->setName('beta');
        $uow->markDirty($entity);
        $uow->flush();

        $this->assertCount(1, $mapper->updatedGraphCalls);
        $this->assertSame($entity, $mapper->updatedGraphCalls[0][0]);
        $this->assertNull($mapper->updatedGraphCalls[0][1]);
    }

    public function testMarkDirtyRejectsUnknownFieldsWithAllowlist(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(7, 'alpha');

        $this->expectException(\RuntimeException::class);
        $uow->markDirty($entity, ['unknown']);
    }

    public function testFlushAutoDetectsChangedEntities(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(10, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '10', $entity);
        $uow->snapshot($entity);

        $entity->setName('beta');
        $uow->flush();

        $this->assertCount(1, $mapper->updatedGraphCalls);
        $this->assertSame($entity, $mapper->updatedGraphCalls[0][0]);
        $this->assertSame(['name' => true], $mapper->updatedGraphCalls[0][1]);
    }

    public function testFlushAutoDetectSkipsUnchangedEntities(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $tx = $this->createMock(TransactionExecutor::class);
        $tx->expects(self::never())->method('beginTransaction');
        $tx->expects(self::never())->method('commit');
        $uow = new UnitOfWork($registry, $tx);

        $entity = new TestTrackedEntity(11, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '11', $entity);
        $uow->snapshot($entity);
        $mapper->idReads = 0;
        $mapper->typeReads = 0;

        $uow->flush();

        self::assertSame(1, $mapper->idReads);
        self::assertSame(1, $mapper->typeReads);
        $this->assertSame([], $mapper->updatedGraphCalls);
        self::assertSame($entity, $registry->getIdentityMap()->get(TestTrackedEntity::class, '11'));
    }

    public function testMissingSnapshotSchedulesAFullUpdateOnlyForItsOwnType(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());
        $entity = new TestTrackedEntity(42, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '42', $entity);
        $registry->getSnapshotMap()->put('AnotherType', '42', $mapper->snapshotEntity($entity));

        $uow->flush();

        self::assertSame([[$entity, null]], $mapper->updatedGraphCalls);
    }

    public function testSnapshotComparisonDistinguishesAbsentFieldsFromNullAndIgnoresKeyOrder(): void
    {
        $entity = new TestTrackedEntity(43, 'alpha');
        $mapper = $this->createMock(WriteGraphMapper::class);
        $mapper->method('extractId')->willReturn(['a:b', 'c']);
        $mapper->method('identityType')->willReturn('Tracked');
        $mapper->method('snapshotEntity')->willReturnOnConsecutiveCalls(
            ['quantity' => 1, 'old' => null],
            ['old' => null, 'quantity' => 1],
            ['quantity' => '1', 'new' => null],
        );
        $mapper->method('supportsFieldUpdate')->willReturn(true);
        $fields = ['quantity' => true, 'new' => true, 'old' => true];
        $mapper->expects(self::once())->method('updateGraph')->with($entity, $fields)->willReturn($fields);
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());
        $uow->snapshot($entity);
        $uow->markDirty($entity);
        self::assertSame(0, $uow->pendingCount());

        $registry->getIdentityMap()->put('Tracked', IdentityKey::encode(['a:b', 'c']), $entity);
        $uow->flush();
    }

    public function testFlushAutoDetectSkipsAlreadyDirtyEntities(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(12, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '12', $entity);
        $uow->snapshot($entity);

        $entity->setName('beta');
        $uow->markDirty($entity);
        $uow->flush();

        $this->assertCount(1, $mapper->updatedGraphCalls);
    }

    public function testFlushAutoDetectSkipsRemovedEntities(): void
    {
        $context = new SessionContext();
        $mapper = new TestChangeTrackingDeleteMapper($context);
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper], $context);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(13, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '13', $entity);
        $uow->snapshot($entity);

        $entity->setName('beta');
        $uow->remove($entity);
        $uow->flush();

        $this->assertSame([], $mapper->updatedGraphCalls);
        $this->assertCount(1, $mapper->deletedGraphCalls);
        self::assertNull($registry->getIdentityMap()->get(TestTrackedEntity::class, '13'));
        self::assertNull($registry->getSnapshotMap()->get(TestTrackedEntity::class, '13'));
    }

    public function testFlushSkipsAutoDetectWhenDisabled(): void
    {
        $mapper = new TestChangeTrackingMapper();
        $registry = new MapperRegistry([TestTrackedEntity::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $entity = new TestTrackedEntity(14, 'alpha');
        $registry->getIdentityMap()->put(TestTrackedEntity::class, '14', $entity);
        $uow->snapshot($entity);

        $uow->setAutoDetectChanges(false);
        $entity->setName('beta');
        $uow->flush();

        $this->assertSame([], $mapper->updatedGraphCalls);
    }
}

final class TestTrackedEntity
{
    public function __construct(private int $id, private string $name) {}

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}

final class TestChangeTrackingMapper implements WriteGraphMapper
{
    public int $idReads = 0;
    public int $typeReads = 0;

    /** @var array<int, array{0:object,1:?array}> */
    public array $updatedGraphCalls = [];

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        $this->updatedGraphCalls[] = [$entity, $fields];
        return $fields;
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(object $owner, string $relation, iterable $items): void {}

    public function removeOrphansByOwner(object $owner, string $relation): void {}

    public function extractId(object $entity): mixed
    {
        ++$this->idReads;
        return $entity instanceof TestTrackedEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        ++$this->typeReads;
        return TestTrackedEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'error';
    }

    public function snapshotEntity(object $entity): array
    {
        if ($entity instanceof TestTrackedEntity) {
            return [
                'id' => $entity->getId(),
                'name' => $entity->getName(),
            ];
        }
        return [];
    }

    public function supportsFieldUpdate(object $entity): bool
    {
        return true;
    }

    public function updateFieldsAllowlist(object $entity): ?array
    {
        return ['name' => true];
    }
}

final class TestChangeTrackingMapperWithoutFields implements WriteGraphMapper
{
    /** @var array<int, array{0:object,1:?array}> */
    public array $updatedGraphCalls = [];

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        $this->updatedGraphCalls[] = [$entity, $fields];
        return $fields;
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(object $owner, string $relation, iterable $items): void {}

    public function removeOrphansByOwner(object $owner, string $relation): void {}

    public function extractId(object $entity): mixed
    {
        return $entity instanceof TestTrackedEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return TestTrackedEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'error';
    }

    public function snapshotEntity(object $entity): array
    {
        if ($entity instanceof TestTrackedEntity) {
            return [
                'id' => $entity->getId(),
                'name' => $entity->getName(),
            ];
        }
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
}

final class TestChangeTrackingDeleteMapper implements WriteGraphMapper, ManagedMapper
{
    /** @var array<int, array{0:object,1:?array}> */
    public array $updatedGraphCalls = [];
    /** @var list<object> */
    public array $deletedGraphCalls = [];

    public function __construct(private readonly SessionContext $context) {}

    public function sessionContext(): SessionContext
    {
        return $this->context;
    }

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        $this->updatedGraphCalls[] = [$entity, $fields];
        return $fields;
    }

    public function deleteGraph(object $entity): void
    {
        $this->deletedGraphCalls[] = $entity;
        $key = (string)$this->extractId($entity);
        $this->context->identityMap->remove($this->identityType($entity), $key);
        $this->context->snapshotMap->remove($this->identityType($entity), $key);
    }

    public function removeOrphans(object $owner, string $relation, iterable $items): void {}

    public function removeOrphansByOwner(object $owner, string $relation): void {}

    public function extractId(object $entity): mixed
    {
        return $entity instanceof TestTrackedEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return TestTrackedEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'error';
    }

    public function snapshotEntity(object $entity): array
    {
        if ($entity instanceof TestTrackedEntity) {
            return [
                'id' => $entity->getId(),
                'name' => $entity->getName(),
            ];
        }
        return [];
    }

    public function supportsFieldUpdate(object $entity): bool
    {
        return true;
    }

    public function updateFieldsAllowlist(object $entity): ?array
    {
        return ['name' => true];
    }
}
