<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapper\WriteGraphMapper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Test\Support\RecordingTransactionExecutor;

final class UnitOfWorkPersistTest extends TestCase
{
    private WriteGraphMapper&MockObject $mapper;
    private RecordingTransactionExecutor $tx;
    private UnitOfWork $work;

    protected function setUp(): void
    {
        $this->mapper = $this->createMock(WriteGraphMapper::class);
        $this->mapper->method('identityType')->willReturn(\stdClass::class);
        $this->tx = new RecordingTransactionExecutor();
        $this->work = new UnitOfWork(new MapperRegistry([\stdClass::class => $this->mapper]), $this->tx);
    }

    public function testAddInsertsEvenWithAnAssignedId(): void
    {
        $entity = (object) ['id' => 10];
        $this->mapper->method('extractId')->willReturn($entity->id);
        $this->mapper->expects(self::never())->method('persistMissingIdPolicy');
        $this->mapper->expects(self::once())->method('insertGraph')->with(self::identicalTo($entity));
        $this->mapper->expects(self::never())->method('updateGraph');

        $this->work->add($entity);
        self::assertSame(1, $this->work->pendingCount());
        self::assertSame([], $this->tx->events);
        $this->work->flush();
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testPersistUpdatesADetachedObjectUsingTheMapperKey(): void
    {
        $entity = (object) ['code' => 'station-1'];
        $this->mapper->method('extractId')->willReturn($entity->code);
        $this->mapper->expects(self::never())->method('persistMissingIdPolicy');
        $this->mapper->expects(self::never())->method('insertGraph');
        $this->mapper->expects(self::once())->method('updateGraph')->with(self::identicalTo($entity), null);

        $this->work->persist($entity);
        self::assertSame([], $this->tx->events);
        $this->work->flush();
        self::assertSame(['begin', 'commit'], $this->tx->events);
    }

    public function testPersistInsertsWithoutAnIdWhenAllowedByTheMapper(): void
    {
        $entity = new \stdClass();
        $this->mapper->method('extractId')->willReturn(null);
        $this->mapper->method('persistMissingIdPolicy')->willReturn('insert');
        $this->mapper->expects(self::once())->method('insertGraph')->with(self::identicalTo($entity));
        $this->mapper->expects(self::never())->method('updateGraph');

        $this->work->persist($entity);
        $this->work->flush();
    }

    public function testRejectedPersistLeavesTheQueueUntouchedAndStillAllowsExplicitAdd(): void
    {
        $entity = new \stdClass();
        $this->mapper->method('extractId')->willReturn(null);
        $this->mapper->expects(self::once())->method('persistMissingIdPolicy')->willReturn('error');
        $this->mapper->expects(self::once())->method('insertGraph')->with(self::identicalTo($entity));

        try {
            $this->work->persist($entity);
            self::fail('Missing ID should be rejected before flush.');
        } catch (\RuntimeException $error) {
            self::assertSame('Cannot persist stdClass without an ID.', $error->getMessage());
        }
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame([], $this->tx->events);

        $this->work->add($entity);
        $this->work->flush();
    }

    public function testRemoveCancelsAnUnflushedInsertEvenWithoutAnId(): void
    {
        $entity = new \stdClass();
        $this->mapper->method('extractId')->willReturn(null);
        $this->mapper->expects(self::never())->method('insertGraph');
        $this->mapper->expects(self::never())->method('deleteGraph');

        $this->work->add($entity);
        $this->work->remove($entity);
        self::assertFalse($this->work->flushPending());
        self::assertSame([], $this->tx->events);
    }

    public static function operationsRequiringAnId(): iterable
    {
        yield ['remove', 'Cannot remove stdClass without an ID.'];
        yield ['snapshot', 'Cannot take a snapshot of stdClass without an ID.'];
        yield ['markDirty', 'Cannot mark stdClass dirty without an ID.'];
    }

    /** @dataProvider operationsRequiringAnId */
    public function testMissingIdIdentifiesTheRejectedOperation(string $method, string $message): void
    {
        $this->mapper->method('extractId')->willReturn(null);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $this->work->{$method}(new \stdClass());
    }
}
