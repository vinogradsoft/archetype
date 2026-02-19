<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkOrphanRemovalTest extends TestCase
{
    public function testOrphanRemovalIsFlushed(): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper], new SharedIdentityMap());
        $tx = new TestTransactionExecutor();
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
        $registry = new MapperRegistry([TestOwner::class => $mapper], new SharedIdentityMap());
        $tx = new TestTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $owner = new TestOwner(2);

        $uow->removeOrphansByOwner($owner, 'projects');
        $uow->flush();

        $this->assertSame([$owner], $mapper->orphans);
        $this->assertSame(['begin', 'commit'], $tx->events);
    }

    public function testRemoveOrphansRejectsInvalidRelationName(): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TestTransactionExecutor());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid relation name: projects.items');

        $uow->removeOrphans(new TestOwner(1), 'projects.items', []);
    }

    public function testOrphanRemovalUnsupportedRelationThrows(): void
    {
        $mapper = new TestOwnerMapper();
        $registry = new MapperRegistry([TestOwner::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TestTransactionExecutor());

        $uow->removeOrphans(new TestOwner(1), 'unknown', [new \stdClass()]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported orphan relation');

        $uow->flush();
    }
}

final class TestOwner
{
    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class TestOwnerMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $orphans = [];

    public function insertGraph(object $entity): void {}

    public function updateGraph(object $entity, ?array $fields = null): void {}

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(string $relation, iterable $items): void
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

    public function removeOrphansByOwner(string $relation, object $owner): void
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

final class TestTransactionExecutor implements TransactionExecutor
{
    /** @var string[] */
    public array $events = [];

    public function beginTransaction(): bool
    {
        $this->events[] = 'begin';
        return true;
    }

    public function commit(): bool
    {
        $this->events[] = 'commit';
        return true;
    }

    public function rollBack(): bool
    {
        $this->events[] = 'rollback';
        return true;
    }

    public function getName(): string
    {
        return 'test';
    }

    public function getLevel(): int
    {
        return 0;
    }
}
