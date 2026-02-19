<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\AttachMergeMapper;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class UnitOfWorkAttachMergeTest extends TestCase
{
    public function testAttachDispatchesToMapper(): void
    {
        $mapper = new TestAttachMergeMapper();
        $registry = new MapperRegistry([TestAttachEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TestAttachMergeTransactionExecutor());

        $entity = new TestAttachEntity(1);
        $uow->attach($entity);

        $this->assertSame([$entity], $mapper->attached);
    }

    public function testMergeDispatchesToMapper(): void
    {
        $mapper = new TestAttachMergeMapper();
        $registry = new MapperRegistry([TestAttachEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TestAttachMergeTransactionExecutor());

        $entity = new TestAttachEntity(2);
        $merged = $uow->merge($entity);

        $this->assertSame($entity, $merged);
        $this->assertSame([$entity], $mapper->merged);
    }
}

final class TestAttachEntity
{
    public function __construct(private int $id) {}

    public function getId(): int
    {
        return $this->id;
    }
}

final class TestAttachMergeMapper implements AttachMergeMapper
{
    /** @var object[] */
    public array $attached = [];
    /** @var object[] */
    public array $merged = [];

    public function attach(object $entity): void
    {
        $this->attached[] = $entity;
    }

    public function merge(object $entity): object
    {
        $this->merged[] = $entity;
        return $entity;
    }
}

final class TestAttachMergeTransactionExecutor implements TransactionExecutor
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
