<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class UnitOfWorkOrphanRemovalTest extends TestCase
{
    public function testOrphanRemovalIsFlushed(): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper]);
        $tx = new RecordingTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $owner = new TestOwner(1);
        $childA = new \stdClass();
        $childB = new \stdClass();

        $uow->removeOrphans($owner, 'projects', [$childA, $childB]);
        $uow->flush();

        $this->assertSame([$childA, $childB], $mapper->orphans);
        $this->assertSame(['begin', 'commit'], $tx->events);
    }

    public function testOrphanRemovalByOwnerIsFlushed(): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper]);
        $tx = new RecordingTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $owner = new TestOwner(2);

        $uow->removeOrphansByOwner($owner, 'projects');
        $uow->flush();

        $this->assertSame([$owner], $mapper->orphans);
        $this->assertSame(['begin', 'commit'], $tx->events);
    }

    public function testCancelledTransactionCanReplayOrphansFromAGenerator(): void
    {
        $mapper = new TestOwnerMapper();
        $uow = new UnitOfWork(new MapperRegistry([TestOwner::class => $mapper]), new RecordingTransactionExecutor());
        $child = new \stdClass();
        $items = (static function () use ($child): \Generator {
            yield $child;
        })();
        $uow->removeOrphans(new TestOwner(1), 'projects', $items);
        try {
            $uow->transactional(static function (UnitOfWork $work): void {
                $work->flush();
                throw new \RuntimeException('cancel');
            });
        } catch (\RuntimeException $error) {
            self::assertSame('cancel', $error->getMessage());
        }
        self::assertSame([$child], $mapper->orphans);
        $mapper->orphans = [];
        $uow->flush();
        self::assertSame([$child], $mapper->orphans);
    }

    public function testOrphanRemovalKeepsTheIdentifierAtYieldTime(): void
    {
        $mapper = new TestOwnerMapper();
        $tx = new RecordingTransactionExecutor();
        $work = new UnitOfWork(new MapperRegistry([TestOwner::class => $mapper]), $tx);
        $children = (static function (): \Generator {
            $child = new TestOwner(1);
            yield $child;
            $child->id = 2;
        })();
        $work->removeOrphans(new TestOwner(3), 'projects', $children);
        try {
            $work->flush();
            self::fail('The removal targeted a different child.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame([], $mapper->orphans);
        self::assertSame([], $tx->events);
    }

    public static function queuedDeletes(): iterable
    {
        yield 'by owner' => [true];
        yield 'by item' => [false];
    }

    /** @dataProvider queuedDeletes */
    public function testAnEarlierGraphCannotSwitchTheOrphanTarget(bool $byOwner): void
    {
        $target = new TestOwner(1);
        $mapper = new TestOwnerMapper();
        $mapper->onInsert = static function () use ($target): void {
            $target->id = 2;
        };
        $tx = new RecordingTransactionExecutor();
        $work = new UnitOfWork(new MapperRegistry([TestOwner::class => $mapper]), $tx);
        $work->add(new TestOwner(4));
        if ($byOwner) {
            $work->removeOrphansByOwner($target, 'projects');
        } else {
            $work->removeOrphans(new TestOwner(3), 'projects', [$target]);
        }

        try {
            $work->flush();
            self::fail('A changed target must stop orphan removal.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('identifier changed', $e->getMessage());
        }
        self::assertSame([], $mapper->orphans);
        self::assertSame(['begin', 'rollback'], $tx->events);
        self::assertSame(2, $work->pendingCount());
    }

    /** @dataProvider queuedDeletes */
    public function testOrphanRemovalCannotSwitchTargetsAfterScheduling(bool $byOwner): void
    {
        $mapper = new TestOwnerMapper();
        $tx = new RecordingTransactionExecutor();
        $work = new UnitOfWork(new MapperRegistry([TestOwner::class => $mapper]), $tx);
        $target = new TestOwner(1);
        if ($byOwner) {
            $work->removeOrphansByOwner($target, 'projects');
        } else {
            $work->removeOrphans(new TestOwner(3), 'projects', [$target]);
        }
        $target->id = 2;
        try {
            $work->flush();
            self::fail('A queued deletion must preserve its original key.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame([], $mapper->orphans);
        self::assertSame([], $tx->events);
        $target->id = 1;
        $work->flush();
        self::assertSame([$target], $mapper->orphans);
    }

    public static function names(): iterable
    {
        foreach (['markDirty', 'removeOrphans', 'removeOrphansByOwner'] as $method) {
            foreach (['name', 'a.b', "name\n"] as $name) {
                yield $method . ' ' . json_encode($name) => [$method, $name];
            }
        }
    }

    /** @dataProvider names */
    public function testOnlyACompleteIdentifierCanEnterTheQueue(string $method, string $name): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());
        $owner = new TestOwner(1);
        if ($name !== 'name') {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage($method === 'markDirty' ? 'Invalid dirty field name' : 'Invalid relation name');
        }
        try {
            match ($method) {
                'markDirty' => $uow->markDirty($owner, [$name]),
                'removeOrphans' => $uow->removeOrphans($owner, $name, []),
                'removeOrphansByOwner' => $uow->removeOrphansByOwner($owner, $name),
            };
        } finally {
            self::assertSame($name === 'name' ? 1 : 0, $uow->pendingCount());
        }
    }

    public function testOrphanRemovalUnsupportedRelationThrows(): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper]);
        $uow = new UnitOfWork($registry, new RecordingTransactionExecutor());

        $uow->removeOrphans(new TestOwner(1), 'unknown', [new \stdClass()]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported orphan relation');

        $uow->flush();
    }
}

final class TestOwner
{
    public function __construct(public int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class TestOwnerMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $orphans = [];

    public ?\Closure $onInsert = null;

    public function insertGraph(object $entity): void
    {
        $this->onInsert?->__invoke();
    }

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        return $fields;
    }

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(object $owner, string $relation, iterable $items): void
    {
        if ($relation !== 'projects') {
            throw new \RuntimeException("Unsupported orphan relation '{$relation}'");
        }
        $out = [];
        foreach ($items as $item) {
            $out[] = $item;
        }
        $this->orphans = $out;
    }

    public function removeOrphansByOwner(object $owner, string $relation): void
    {
        if ($relation !== 'projects') {
            throw new \RuntimeException("Unsupported orphan relation '{$relation}'");
        }
        $this->orphans = [$owner];
    }

    public function extractId(object $entity): mixed
    {
        return $entity instanceof TestOwner ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return TestOwner::class;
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
}
