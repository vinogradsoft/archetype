<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkPersistTest extends TestCase
{
    public function testPersistUpdatesDetachedEntity(): void
    {
        $mapper = new TestPersistMapper();
        $registry = new MapperRegistry([TestEntityWithId::class => $mapper], new SharedIdentityMap());
        $tx = new PersistTestTransactionExecutor();
        $uow = new UnitOfWork($registry, $tx);

        $entity = new TestEntityWithId(10);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame([$entity], $mapper->updated);
        $this->assertSame(['begin', 'commit'], $tx->events);
    }

    public function testPersistRequiresIdWhenExtractIdReturnsNull(): void
    {
        $mapper = new TestPersistMapper();
        $registry = new MapperRegistry([TestEntityWithId::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new PersistTestTransactionExecutor());

        $this->expectException(\RuntimeException::class);

        $uow->persist(new TestEntityWithId(null));
    }

    public function testPersistAllowsEntityWithoutId(): void
    {
        $mapper = new TestPersistMapperNoId();
        $registry = new MapperRegistry([TestEntityWithoutId::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new PersistTestTransactionExecutor());

        $entity = new TestEntityWithoutId();
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame([$entity], $mapper->updated);
    }
}

final class TestEntityWithId
{
    public function __construct(private ?int $id) {}

    public function getId(): ?int
    {
        return $this->id;
    }
}

final class TestEntityWithoutId
{
}

final class TestPersistMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $updated = [];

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
        return $entity instanceof TestEntityWithId ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return TestEntityWithId::class;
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

final class TestPersistMapperNoId implements WriteGraphMapper
{
    /** @var object[] */
    public array $updated = [];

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
        return 1; // always has an id
    }

    public function identityType(object $entity): string
    {
        return TestEntityWithId::class;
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

final class PersistTestTransactionExecutor implements TransactionExecutor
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
