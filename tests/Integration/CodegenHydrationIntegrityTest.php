<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoTransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

final class Inspection
{
    public int $id = 1;
    public string $title = 'original';
    public int $score = 10;
    public ?\Closure $onScore = null;

    public function setScore(int $score): void
    {
        if ($score < 0) {
            throw new \DomainException('Negative score');
        }
        $this->score = $score;
        if ($this->onScore !== null) {
            ($this->onScore)();
        }
    }

    public function getScore(): int
    {
        if ($this->score > 100) {
            throw new \DomainException('Invalid snapshot');
        }
        return $this->score;
    }
}

interface InspectionRepository
{
    public function find(int $id): Inspection;
    public function lock(int $id): Inspection;
    public function save(Inspection $entry): void;
}

/** @requires extension pdo_sqlite */
final class CodegenHydrationIntegrityTest extends TestCase
{
    private const array ROW = ['id' => 1, 'title' => 'original', 'score' => 10];

    private MapperRegistry $registry;
    private PdoTransactionExecutor $tx;

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration" classPrefix="Inspection" interface="Test\Integration\InspectionRepository">
              <resultMap id="Inspection" type="Test\Integration\Inspection" update="save">
                <id property="id" column="id" cast="strict:int"/>
                <result property="title" column="title"/>
                <result property="score" column="score" cast="strict:int" readAccess="getter" writeAccess="setter"/>
              </resultMap>
              <select id="find" resultMap="Inspection">
                SELECT id, title, score FROM inspections WHERE id = #{id}
              </select>
              <select id="lock" resultMap="Inspection" lock="update">
                SELECT id, title, score FROM inspections WHERE id = #{id}
              </select>
              <update id="save">
                UPDATE inspections SET title = #{entry.title}, score = #{entry.score} WHERE id = #{entry.id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    private function mapper(array ...$rows): InspectionMapper
    {
        $this->tx = new PdoTransactionExecutor('default', new \PDO('sqlite::memory:'));
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($this->tx);
        $client->expects(self::never())->method('update');
        $client->method('select')->willReturnOnConsecutiveCalls(...array_map(static fn(array $row) => [$row], $rows));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $context = new SessionContext();
        $this->registry = new MapperRegistry([Inspection::class => InspectionRegistry::create($clients, $context)], $context);
        return $this->registry->getMapper(Inspection::class);
    }

    public static function registrationPaths(): iterable
    {
        yield 'read' => ['find'];
        yield 'attach' => ['attach'];
        yield 'merge' => ['merge'];
    }

    /** @dataProvider registrationPaths */
    public function testThrowingSnapshotCannotPublishAnIdentity(string $method): void
    {
        $bad = new Inspection();
        $bad->score = 101;
        $mapper = $method === 'find'
            ? $this->mapper(['score' => 101] + self::ROW, self::ROW)
            : $this->mapper(self::ROW);
        try {
            $mapper->{$method}($method === 'find' ? 1 : $bad);
            self::fail('The getter must reject the first snapshot.');
        } catch (\DomainException $error) {
            self::assertSame('Invalid snapshot', $error->getMessage());
        }
        $this->assertDetached();
        self::assertSame(10, $mapper->find(1)->score);
    }

    public function testEquivalentStringAndIntegerKeysShareOneUnitOfWorkEntry(): void
    {
        $mapper = $this->mapper(['id' => '1'] + self::ROW, self::ROW);
        $entry = $mapper->find(1);
        self::assertSame(1, $entry->id);
        self::assertSame($entry, $mapper->find(1));
        (new UnitOfWork($this->registry, $this->tx))->flush();
        self::assertSame($entry, $this->registry->getIdentityMap()->get(Inspection::class, '1'));
    }

    public function testAnIntegerCastCannotChangeTheIdentityKey(): void
    {
        $mapper = $this->mapper(['id' => '001'] + self::ROW, self::ROW);
        try {
            $mapper->find(1);
            self::fail('A key that cannot round-trip must fail before registration.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('identity', $error->getMessage());
        }
        self::assertSame([], $this->registry->getIdentityMap()->getAll());
        self::assertSame(1, $mapper->find(1)->id);
    }

    public static function badRows(): iterable
    {
        yield 'missing column' => [['id' => 1, 'title' => 'changed'], 'Missing column'];
        yield 'cast' => [['id' => 1, 'title' => 'changed', 'score' => 'abc'], 'Strict int cast failed'];
        yield 'overflow' => [['id' => 1, 'title' => 'changed', 'score' => str_repeat('9', 40)], 'Strict int cast failed'];
    }

    /** @dataProvider badRows */
    public function testFailedConversionLeavesAllFieldsUntouched(array $row, string $message): void
    {
        $mapper = $this->mapper(self::ROW, $row);
        $entry = $mapper->find(1);
        $this->tx->beginTransaction();
        try {
            $mapper->lock(1);
            self::fail('The last field is invalid.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        } finally {
            $this->tx->rollBack();
        }
        self::assertSame('original', $entry->title);
        self::assertSame(10, $entry->score);
        (new UnitOfWork($this->registry, $this->tx))->flush();
    }

    public static function applicationFailures(): iterable
    {
        yield 'setter' => [-1, 'Negative score'];
        yield 'getter' => [101, 'Invalid snapshot'];
    }

    /** @dataProvider applicationFailures */
    public function testFailedRefreshCannotBecomeAnAutomaticUpdate(int $score, string $message): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'changed', 'score' => $score] + self::ROW, self::ROW);
        $entry = $mapper->find(1);
        $this->tx->beginTransaction();
        try {
            $mapper->lock(1);
            self::fail('The application should reject the new state.');
        } catch (\DomainException $error) {
            self::assertSame($message, $error->getMessage());
        }
        $this->assertDetached();
        $this->tx->rollBack();
        $this->assertDetached();
        (new UnitOfWork($this->registry, $this->tx))->flush();
        $reloaded = $mapper->find(1);
        self::assertNotSame($entry, $reloaded);
        self::assertSame('original', $reloaded->title);
    }

    public function testSetterCannotPublishARefreshInAReplacementTransaction(): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'changed'] + self::ROW);
        $entry = $mapper->find(1);
        $tx = $this->tx;
        $entry->onScore = static function () use ($tx): void {
            $tx->rollBack();
            $tx->beginTransaction();
        };
        $tx->beginTransaction();
        try {
            $mapper->lock(1);
            self::fail('The lock belongs to a finished transaction.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level changed', $error->getMessage());
            $this->assertDetached();
        } finally {
            $tx->rollBack();
        }
    }

    public function testBulkRollbackCannotRestoreTheInstanceRejectedDuringRefresh(): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'partial', 'score' => -1] + self::ROW, self::ROW);
        $entry = $mapper->find(1);
        $work = new UnitOfWork($this->registry, $this->tx);
        try {
            $work->persistAll([$entry], static fn() => $mapper->lock(1), bulkThreshold: 1);
            self::fail('The setter must reject the locked row.');
        } catch (\DomainException $error) {
            self::assertSame('Negative score', $error->getMessage());
        }
        self::assertSame(0, $this->tx->getLevel());
        $this->assertDetached();
        $work->flush();
        self::assertNotSame($entry, $mapper->find(1));
    }

    public static function rejectedRefresh(): iterable
    {
        yield 'failed setter' => [-1, false];
        yield 'refreshed then rolled back' => [20, false];
        yield 'failed after a queued write' => [-1, true];
        yield 'rolled back after a queued write' => [20, true];
    }

    /** @dataProvider rejectedRefresh */
    public function testDiscardedRefreshCannotBeWrittenByTheNextFlush(int $score, bool $queued): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'temporary', 'score' => $score] + self::ROW, self::ROW);
        $entry = $mapper->find(1);
        $work = new UnitOfWork($this->registry, $this->tx);
        if ($queued) {
            $work->persist($entry);
        }
        $this->tx->beginTransaction();
        try {
            self::assertSame($entry, $mapper->lock(1));
            self::assertSame(20, $score);
        } catch (\DomainException $error) {
            self::assertSame(-1, $score);
            self::assertSame('Negative score', $error->getMessage());
        } finally {
            $this->tx->rollBack();
        }
        self::assertSame('temporary', $entry->title);
        $this->assertDetached();
        if (!$queued) {
            $work->persist($entry);
        }
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $work->flush();
                self::fail('A discarded refresh must be reloaded before writing.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('discarded locked refresh', $error->getMessage());
                self::assertSame(1, $work->pendingCount());
            }
        }
        $work->clear();
        $valid = $mapper->find(1);
        self::assertNotSame($entry, $valid);
        self::assertSame('original', $valid->title);
        $work->flush();
    }

    public static function staleOperations(): iterable
    {
        foreach (['attach', 'merge', 'snapshot', 'updateGraph', 'persistAll', 'removeAll'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /** @dataProvider staleOperations */
    public function testAStaleObjectCannotReplaceAFreshInstance(string $operation): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'temporary'] + self::ROW, self::ROW);
        $entry = $mapper->find(1);
        $work = new UnitOfWork($this->registry, $this->tx);
        $this->tx->beginTransaction();
        self::assertSame($entry, $mapper->lock(1));
        $this->tx->rollBack();
        $fresh = $mapper->find(1);
        try {
            match ($operation) {
                'updateGraph' => $mapper->updateGraph($entry),
                'persistAll', 'removeAll' => $work->{$operation}(
                    [$entry],
                    static fn() => self::fail('A bulk callback must never see the discarded instance.'),
                    bulkThreshold: 1,
                ),
                default => $work->{$operation}($entry),
            };
            self::fail('A discarded instance must be rejected.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('discarded locked refresh', $error->getMessage());
        }
        self::assertSame($fresh, $this->registry->getIdentityMap()->get(Inspection::class, '1'));
        self::assertSame('original', $this->registry->getSnapshotMap()->get(Inspection::class, '1')['title']);
        $work->flush();
    }

    public function testFailedRefreshIsRejectedEvenWhenTheSetterAlreadyRolledBackTheRead(): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'temporary'] + self::ROW);
        $this->tx->beginTransaction();
        $entry = $mapper->find(1);
        $entry->onScore = $this->tx->rollBack(...);
        try {
            $mapper->lock(1);
            self::fail('The setter closed the transaction.');
        } catch (\LogicException $error) {
            self::assertSame(0, $this->tx->getLevel());
        }
        $this->assertDetached();
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('discarded locked refresh');
        $mapper->updateGraph($entry);
    }

    public function testDiscardedInstanceIsNotRetainedByTheSession(): void
    {
        $mapper = $this->mapper(self::ROW, ['title' => 'temporary'] + self::ROW);
        $entry = $mapper->find(1);
        $reference = \WeakReference::create($entry);
        $this->tx->beginTransaction();
        self::assertSame($entry, $mapper->lock(1));
        $this->tx->rollBack();
        unset($entry);
        self::assertNull($reference->get());
    }

    private function assertDetached(): void
    {
        self::assertNull($this->registry->getIdentityMap()->get(Inspection::class, '1'));
        self::assertNull($this->registry->getSnapshotMap()->get(Inspection::class, '1'));
    }
}
