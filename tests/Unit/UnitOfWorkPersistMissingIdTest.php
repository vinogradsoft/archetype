<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkPersistMissingIdTest extends TestCase
{
    public function testPersistMissingIdCanInsert(): void
    {
        $mapper = new TestPersistMissingIdMapper();
        $registry = new MapperRegistry([TestPersistMissingIdEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TestPersistMissingIdTransactionExecutor());

        $entity = new TestPersistMissingIdEntity(null);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame([$entity], $mapper->inserted);
    }
}

final class TestPersistMissingIdEntity
{
    public function __construct(private ?int $id) {}

    public function getId(): ?int
    {
        return $this->id;
    }
}

final class TestPersistMissingIdMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $inserted = [];

    public function insertGraph(object $entity): void
    {
        $this->inserted[] = $entity;
    }

    public function updateGraph(object $entity, ?array $fields = null): void {}

    public function deleteGraph(object $entity): void {}

    public function removeOrphans(string $relation, iterable $items): void {}

    public function removeOrphansByOwner(string $relation, object $owner): void {}

    public function extractId(object $entity): mixed
    {
        return $entity instanceof TestPersistMissingIdEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return TestPersistMissingIdEntity::class;
    }

    public function persistMissingIdPolicy(object $entity): string
    {
        return 'insert';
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

final class TestPersistMissingIdTransactionExecutor implements TransactionExecutor
{
    public function beginTransaction(): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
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
