<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\TransactionCapabilitiesProvider;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SharedIdentityMap;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class UnitOfWorkTransactionCapabilitiesTest extends TestCase
{
    public function testFlushThrowsWhenTransactionsAreExplicitlyUnsupported(): void
    {
        $mapper = new TxCapsMapper();
        $registry = new MapperRegistry([TxCapsEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TxCapsUnsupportedExecutor());

        $uow->persist(new TxCapsEntity(1));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("does not support transactions (flush)");
        $uow->flush();
    }

    /** @dataProvider transactionRequiringOptions */
    public function testEmptyFlushStillValidatesTransactionSupport(FlushOptions $options): void
    {
        $uow = new UnitOfWork(new MapperRegistry(), new TxCapsUnsupportedExecutor());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not support transactions (flush)');
        $uow->flush($options);
    }

    public static function transactionRequiringOptions(): iterable
    {
        yield 'default' => [FlushOptions::perFlush()];
        yield 'no outer transaction' => [FlushOptions::joinExisting()];
        yield 'no fast path' => [FlushOptions::fastSingleStatement()];
    }

    public function testTransactionalThrowsWhenTransactionsAreExplicitlyUnsupported(): void
    {
        $mapper = new TxCapsMapper();
        $registry = new MapperRegistry([TxCapsEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TxCapsUnsupportedExecutor());

        $called = false;
        try {
            $uow->transactional(static function () use (&$called): void {
                $called = true;
            });
            self::fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('does not support transactions (transactional)', $e->getMessage());
        }

        $this->assertFalse($called);
    }

    public function testBulkOperationThrowsWhenTransactionsAreExplicitlyUnsupported(): void
    {
        $mapper = new TxCapsMapper();
        $registry = new MapperRegistry([TxCapsEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, new TxCapsUnsupportedExecutor());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("does not support transactions (bulk operation)");
        $uow->persistAll(
            [new TxCapsEntity(3)],
            static function (array $_): void {
            },
            bulkThreshold: 1
        );
    }

    public function testWithoutTransactionFlushSkipsCapabilityCheck(): void
    {
        $mapper = new TxCapsMapper();
        $tx = new TxCapsUnsupportedExecutor();
        $registry = new MapperRegistry([TxCapsEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, $tx);

        $entity = new TxCapsEntity(4);
        $uow->persist($entity);
        $uow->flush(FlushOptions::withoutTransaction());

        $this->assertSame([$entity], $mapper->updated);
        $this->assertSame([], $tx->events);
    }

    public function testJoinExistingWithOuterTransactionSkipsCapabilityCheck(): void
    {
        $mapper = new TxCapsMapper();
        $tx = new TxCapsUnsupportedExecutor(initialLevel: 1);
        $registry = new MapperRegistry([TxCapsEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, $tx);

        $entity = new TxCapsEntity(5);
        $uow->persist($entity);
        $uow->flush(FlushOptions::joinExisting());

        $this->assertSame([$entity], $mapper->updated);
        $this->assertSame([], $tx->events);
    }

    public function testBasicExecutorCanRunTransactionsWithoutACapabilityProvider(): void
    {
        $mapper = new TxCapsMapper();
        $tx = new RecordingTransactionExecutor();
        $registry = new MapperRegistry([TxCapsEntity::class => $mapper], new SharedIdentityMap());
        $uow = new UnitOfWork($registry, $tx);

        $entity = new TxCapsEntity(6);
        $uow->persist($entity);
        $uow->flush();

        $this->assertSame([$entity], $mapper->updated);
        $this->assertSame(['begin', 'commit'], $tx->events);
    }
}

final class TxCapsEntity
{
    public function __construct(private int $id)
    {
    }

    public function getId(): int
    {
        return $this->id;
    }
}

final class TxCapsMapper implements WriteGraphMapper
{
    /** @var object[] */
    public array $updated = [];

    public function insertGraph(object $entity): void
    {
    }

    public function updateGraph(object $entity, ?array $fields = null): ?array
    {
        $this->updated[] = $entity;
        return $fields;
    }

    public function deleteGraph(object $entity): void
    {
    }

    public function removeOrphans(object $owner, string $relation, iterable $items): void
    {
    }

    public function removeOrphansByOwner(object $owner, string $relation): void
    {
    }

    public function extractId(object $entity): mixed
    {
        return $entity instanceof TxCapsEntity ? $entity->getId() : null;
    }

    public function identityType(object $entity): string
    {
        return TxCapsEntity::class;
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

final class TxCapsUnsupportedExecutor extends RecordingTransactionExecutor implements TransactionCapabilitiesProvider
{
    public function supportsTransactions(): bool
    {
        return false;
    }

    public function isTransactionActive(): bool
    {
        return false;
    }
}
