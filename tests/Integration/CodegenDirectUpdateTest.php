<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\TransactionExecutor;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Generated\ManagedStations\CachedStationRegistry;
use Test\Generated\ManagedStations\LookupStationRegistry;
use Test\Generated\ManagedStations\PlainStationDataAccess;
use Test\Generated\ManagedStations\PlainStationRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;
use Test\Support\WeatherStation;

/** @requires extension pdo_sqlite */
final class CodegenDirectUpdateTest extends TestCase
{
    private const string UPDATE = 'UPDATE stations SET degrees_c = :station__temperature WHERE id = :station__id';

    private PdoClient $db;
    private ClientRegistry $clients;
    private SessionContext $context;
    private UnitOfWork $work;
    /** @var list<array{string, array<string, mixed>}> */
    private array $updates = [];

    public static function setUpBeforeClass(): void
    {
        $source = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-managed-stations.xml');
        foreach (['Plain', 'Lookup', 'Cached'] as $mode) {
            $xml = str_replace('<mapper ', '<mapper classPrefix="' . $mode . 'Station" ', $source);
            if ($mode === 'Plain') {
                $xml = str_replace(' lookup="primaryKey"', '', $xml);
            } elseif ($mode === 'Cached') {
                $xml = str_replace('<resultMap ', '<resultMap cacheUsage="nonstrict_read_write" ', $xml);
            }
            GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml($xml)));
        }
    }

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE stations (id INTEGER PRIMARY KEY, degrees_c INTEGER CHECK (degrees_c < 60))');
        $this->db->insert('INSERT INTO stations VALUES (1, 12), (2, 20)');
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->context = new SessionContext();
        $this->db->setLogger(function (string $kind, string $sql, ?array $bindings): void {
            if ($kind === 'update') {
                $this->updates[] = [$sql, $bindings];
            }
        });
    }

    private function writer(bool $lookup = false): object
    {
        $writer = $lookup ? LookupStationRegistry::create($this->clients, $this->context)
            : PlainStationRegistry::create($this->clients, $this->context);
        $registry = new MapperRegistry([WeatherStation::class => $writer], $this->context);
        $this->work = new UnitOfWork($registry, $this->db->getTransactionManager());
        return $writer;
    }

    private function assertTracked(WeatherStation $station, int $original): void
    {
        $id = (string)$station->id;
        self::assertSame($station, $this->context->identityMap->get(WeatherStation::class, $id));
        self::assertSame(['temperature' => $original], $this->context->snapshotMap->get(WeatherStation::class, $id));
    }

    private function degrees(int $id = 1): int
    {
        return $this->db->select('SELECT degrees_c FROM stations WHERE id = :id', ['id' => $id])[0]['degrees_c'];
    }

    /** @return array{string, array<string, int>} */
    private static function update(int $temperature, int $id = 1): array
    {
        return [self::UPDATE, ['station__temperature' => $temperature, 'station__id' => $id]];
    }

    public static function writeModes(): iterable
    {
        foreach (['plain', 'lookup'] as $mode) {
            foreach (['flush', 'twice', 'graph', 'direct'] as $operation) {
                yield "$mode $operation" => [$mode === 'lookup', $operation];
            }
        }
    }

    /** @dataProvider writeModes */
    public function testOneWritePerEditAndTheNextEditIsStillTracked(bool $lookup, string $operation): void
    {
        $mapper = $this->writer($lookup);
        $station = $mapper->readStation(1);
        $station->temperature = 15;
        $this->assertTracked($station, 12);
        self::assertSame(12, $this->degrees());

        match ($operation) {
            'graph' => $mapper->updateGraph($station),
            'direct' => $mapper->changeTemperature($station),
            default => $this->work->flush(),
        };
        self::assertSame([self::update(15)], $this->updates);
        self::assertSame(15, $this->degrees());
        $this->assertTracked($station, 15);

        if ($operation !== 'flush') {
            $this->work->flush();
            self::assertSame([self::update(15)], $this->updates);
            $this->assertTracked($station, 15);
        }
        $station->temperature = 18;
        $this->work->flush();
        $this->work->flush();
        self::assertSame([self::update(15), self::update(18)], $this->updates);
        self::assertSame(18, $this->degrees());
        $this->assertTracked($station, 18);
    }

    public function testLookupInAnotherMapperDoesNotDiscardOtherPendingEdits(): void
    {
        $writer = $this->writer();
        $reader = LookupStationRegistry::create($this->clients, $this->context);
        $separate = new SessionContext();
        $independent = LookupStationRegistry::create($this->clients, $separate);
        $station = $reader->readStation(1);
        $other = $reader->readStation(2);
        $copy = $independent->readStation(1);
        self::assertNotSame($station, $copy);
        $other->temperature = 25;
        $station->temperature = 15;
        $writer->changeTemperature($station);
        $this->assertTracked($station, 15);
        $this->assertTracked($other, 20);
        self::assertSame($station, $reader->readStation(1));
        self::assertSame($copy, $independent->readStation(1));
        self::assertSame(['temperature' => 12], $separate->snapshotMap->get(WeatherStation::class, '1'));
        $this->work->flush();
        self::assertSame([self::update(15), self::update(25, 2)], $this->updates);
        $this->assertTracked($other, 25);
        self::assertSame(25, $this->degrees(2));
    }

    public static function explicitUpdates(): iterable
    {
        yield 'persist' => ['persist'];
        yield 'markDirty' => ['markDirty'];
    }

    /** @dataProvider explicitUpdates */
    public function testExplicitUpdateIsNotConsumedByTheDirectStatement(string $schedule): void
    {
        $mapper = $this->writer(true);
        $station = $mapper->readStation(1);
        $station->temperature = 15;
        $this->work->{$schedule}($station);
        $mapper->changeTemperature($station);
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame([self::update(15), self::update(15)], $this->updates);
        $this->assertTracked($station, 15);
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testNextFlushAlsoInvalidatesARepopulatedNeighbourRegion(): void
    {
        $writer = $this->writer();
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $reader = CachedStationRegistry::create($this->clients, $this->context, $cache);
        $station = $reader->readStation(1);
        $reader->readStation(2);
        $station->temperature = 15;
        $writer->changeTemperature($station);
        $fresh = fn() => CachedStationRegistry::create($this->clients, new SessionContext(), $cache);
        self::assertSame(15, $fresh()->readStation(1)->temperature);
        self::assertTrue($reader->containsEntity(WeatherStation::class, 1));
        $station->temperature = 18;
        $this->work->flush();
        $this->assertTracked($station, 18);
        self::assertSame(18, $this->degrees());
        self::assertSame(18, $fresh()->readStation(1)->temperature);
        self::assertTrue($reader->containsEntity(WeatherStation::class, 2));
        self::assertSame([self::update(15), self::update(18)], $this->updates);
    }

    public function testTransactionalFlushDoesNotRepeatADirectWriteAndRollbackRestoresTheSnapshot(): void
    {
        $mapper = $this->writer();
        $station = $mapper->readStation(1);
        $station->temperature = 15;
        try {
            $this->work->transactional(function () use ($mapper, $station): void {
                $mapper->changeTemperature($station);
                $this->assertTracked($station, 15);
                throw new \DomainException('cancel');
            });
            self::fail('Expected rollback');
        } catch (\DomainException $e) {
            self::assertSame('cancel', $e->getMessage());
        }
        self::assertSame(12, $this->degrees());
        $this->assertTracked($station, 12);
        $this->work->transactional(fn() => $mapper->changeTemperature($station));
        $this->assertTracked($station, 15);
        self::assertSame(15, $this->degrees());
        self::assertSame([self::update(15), self::update(15)], $this->updates);
    }

    public static function opaqueUpdates(): iterable
    {
        $set = 'UPDATE stations SET degrees_c = #{station.temperature}';
        $where = ' WHERE id = #{station.id}';
        yield 'expression' => ['Computed', $set . ' + 1' . $where, 16, 20];
        yield 'batch' => ['Batch', $set . ' WHERE id >= #{station.id}', 15, 15];
        yield 'wrong key' => ['Key', $set . ' WHERE id = #{station.temperature}', 12, 20];
        yield 'wrong table' => ['Table', str_replace('stations', 'archive', $set) . $where, 12, 20];
        yield 'extra predicate' => ['Filter', $set . $where . ' AND degrees_c = 12', 15, 20];
        yield 'alternative' => ['Alternative', $set . $where . ' OR id = 2', 15, 15];
        yield 'duplicate target' => ['Repeated', $set . ', degrees_c = 17' . $where, 17, 20];
    }

    private function customWriter(string $prefix, string $sql, bool $lookup): object
    {
        $xml = str_replace(
            ['<mapper ', 'UPDATE stations SET degrees_c = #{station.temperature} WHERE id = #{station.id}'],
            ['<mapper classPrefix="' . $prefix . 'Station" ', $sql],
            file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-managed-stations.xml'),
        );
        if (!$lookup) {
            $xml = str_replace(' lookup="primaryKey"', '', $xml);
        }
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry::create($this->clients, $this->context);
    }

    public function testComputedAssignmentWithoutLookupNeedsAnExplicitReload(): void
    {
        $mapper = $this->customWriter(
            'Opaque', 'UPDATE stations SET degrees_c = #{station.temperature} + 1 WHERE id = #{station.id}', false,
        );
        $registry = new MapperRegistry([WeatherStation::class => $mapper], $this->context);
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $station = $mapper->readStation(1);
        $station->temperature = 15;
        $mapper->changeTemperature($station);
        $this->assertTracked($station, 12);
        self::assertSame(16, $this->degrees());
        $work->clearManagedState();
        $reloaded = $mapper->readStation(1);
        self::assertNotSame($station, $reloaded);
        $this->assertTracked($reloaded, 16);
        $work->flush();
        self::assertCount(1, $this->updates);
    }

    /** @dataProvider opaqueUpdates */
    public function testArbitrarySqlStillInvalidatesTheLookupType(string $prefix, string $sql, int $first, int $second): void
    {
        $this->db->update('CREATE TABLE archive AS SELECT * FROM stations');
        $this->updates = [];
        $mapper = $this->customWriter($prefix, $sql, true);
        $station = $mapper->readStation(1);
        $mapper->readStation(2);
        $station->temperature = 15;
        $mapper->changeTemperature($station);
        self::assertCount(1, $this->updates);
        foreach (['1', '2'] as $key) {
            self::assertNull($this->context->identityMap->get(WeatherStation::class, $key));
            self::assertNull($this->context->snapshotMap->get(WeatherStation::class, $key));
        }
        self::assertSame([$first, $second], [$this->degrees(), $this->degrees(2)]);
        self::assertSame($first, $mapper->readStation(1)->temperature);
    }

    public function testCopyDoesNotConfirmTheOriginalOrAttachItself(): void
    {
        $mapper = $this->writer();
        $station = $mapper->readStation(1);
        $other = $mapper->readStation(2);
        $station->temperature = 13;
        $copy = clone $station;
        $copy->temperature = 15;
        $mapper->changeTemperature($copy);
        self::assertNull($this->context->identityMap->get(WeatherStation::class, '1'));
        self::assertNull($this->context->snapshotMap->get(WeatherStation::class, '1'));
        $this->assertTracked($other, 20);
        $this->work->flush();
        self::assertSame([self::update(15)], $this->updates);
        self::assertSame(15, $mapper->readStation(1)->temperature);
    }

    /** @dataProvider writeMethods */
    public function testReplacementDuringSqlCannotReceiveTheWritersSnapshot(string $method): void
    {
        $writer = $this->writer();
        $station = $writer->readStation(1);
        $replacement = clone $station;
        $station->temperature = 15;
        $switched = false;
        $this->db->setLogger(function (string $kind) use ($replacement, &$switched): void {
            if ($kind === 'update') {
                $this->work->clearManagedState();
                $this->work->attach($replacement);
                $switched = true;
            }
        });
        $writer->{$method}($station);
        $this->db->setLogger(null);
        self::assertTrue($switched);
        self::assertNull($this->context->identityMap->get(WeatherStation::class, '1'));
        self::assertNull($this->context->snapshotMap->get(WeatherStation::class, '1'));
        $this->work->flush();
        self::assertSame(15, $this->degrees());
        self::assertSame(15, $writer->readStation(1)->temperature);
    }

    public function testChangedIdIsRejectedBeforeDirectSql(): void
    {
        $mapper = $this->writer();
        $station = $mapper->readStation(1);
        $station->id = 2;
        try {
            $mapper->changeTemperature($station);
            self::fail('The caller redirected a managed write to another key.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('identifier changed', $e->getMessage());
        }
        self::assertSame([], $this->updates);
        self::assertSame(20, $this->degrees(2));
    }

    public function testStandaloneDataAccessHasNoManagedKeyOrSnapshot(): void
    {
        $station = $this->writer()->readStation(1);
        $station->temperature = 15;
        $access = new PlainStationDataAccess($this->clients);
        self::assertSame(['rowCount' => 1], $access->changeTemperature($station));
        self::assertSame([self::update(15)], $this->updates);
        self::assertSame(15, $this->degrees());
        $this->assertTracked($station, 12);
    }

    public static function writeMethods(): iterable
    {
        yield 'direct' => ['changeTemperature'];
        yield 'graph' => ['updateGraph'];
    }

    /** @dataProvider writeMethods */
    public function testLazyClientResolutionCannotRedirectAWriteToAnotherKey(string $method): void
    {
        $reader = $this->writer();
        $station = $reader->readStation(1);
        $other = $reader->readStation(2);
        $station->temperature = 15;
        $clients = new ClientRegistry();
        $clients->register('default', function () use ($station): Client {
            $station->id = 2;
            return $this->db;
        });
        $writer = PlainStationRegistry::create($clients, $this->context);
        try {
            $writer->{$method}($station);
            self::fail('The client factory changed a managed key.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame([], $this->updates);
        self::assertSame(12, $this->degrees(1));
        self::assertSame(20, $this->degrees(2));
        $this->assertTracked($other, 20);
    }

    public function testAnActiveTransactionNeedsRollbackHooksEvenWithoutAPublicLookup(): void
    {
        $station = $this->writer()->readStation(1);
        $station->temperature = 15;
        $tx = $this->createStub(TransactionExecutor::class);
        $tx->method('getLevel')->willReturn(1);
        $tx->method('getScopeId')->willReturn(1);
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->expects(self::never())->method('update');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = PlainStationRegistry::create($clients, $this->context);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('transaction hooks');
        $mapper->changeTemperature($station);
    }

    public function testZeroAffectedRowsAndSqlFailureDoNotAdvanceTheSnapshotOfAVoidMethod(): void
    {
        $mapper = $this->writer();
        $station = $mapper->readStation(1);
        $station->temperature = 99;
        try {
            $mapper->changeTemperature($station);
            self::fail('Expected a constraint violation.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('CHECK', $e->getMessage());
        }
        $this->assertTracked($station, 12);
        self::assertSame(12, $this->degrees());
        $this->db->delete('DELETE FROM stations WHERE id = 1');
        $station->temperature = 15;
        $mapper->changeTemperature($station);
        $this->assertTracked($station, 12);
        $this->db->insert('INSERT INTO stations VALUES (1, 12)');
        $this->work->flush();
        self::assertSame(15, $this->degrees());
        $this->assertTracked($station, 15);
    }

    /** @dataProvider writeMethods */
    public function testZeroRowsKeepPendingEditsAndEvictTheCachedRow(string $method): void
    {
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $reader = CachedStationRegistry::create($this->clients, $this->context, $cache);
        $station = $reader->readStation(1);
        $reader->readStation(2);
        $this->db->delete('DELETE FROM stations WHERE id=1');
        $station->temperature = 15;
        $this->writer()->{$method}($station);
        $this->assertTracked($station, 12);
        self::assertTrue($reader->containsEntity(WeatherStation::class, 2));
        self::assertFalse($reader->containsEntity(WeatherStation::class, 1));
        $fresh = CachedStationRegistry::create($this->clients, new SessionContext(), $cache);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No rows returned');
        $fresh->readStation(1);
    }

    /** @dataProvider writeMethods */
    public function testRollbackOfMissingRowKeepsTheCachedRowAndPendingEdit(string $method): void
    {
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $reader = CachedStationRegistry::create($this->clients, $this->context, $cache);
        $station = $reader->readStation(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->delete('DELETE FROM stations WHERE id=1');
        $station->temperature = 15;
        $this->writer()->{$method}($station);
        self::assertTrue($reader->containsEntity(WeatherStation::class, 1));
        self::assertTrue($tx->rollBack());
        self::assertTrue($reader->containsEntity(WeatherStation::class, 1));
        $this->assertTracked($station, 12);
        $this->work->flush();
        self::assertFalse($reader->containsEntity(WeatherStation::class, 1));
        $this->assertTracked($station, 15);
        self::assertSame(15, $this->degrees());
    }

    /** @dataProvider writeMethods */
    public function testUntrustedRowCountCannotConfirmAnUpdateByDeclaredKey(string $method): void
    {
        $this->db->update('DROP TABLE stations');
        $this->db->update('CREATE TABLE stations (id INTEGER, degrees_c INTEGER)');
        $this->db->insert('INSERT INTO stations VALUES (1, 12), (1, 13)');
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $reader = CachedStationRegistry::create($this->clients, $this->context, $cache);
        $station = $reader->readStation(1);
        $station->temperature = 15;
        try {
            $this->writer()->{$method}($station);
            self::assertSame('changeTemperature', $method);
        } catch (\RuntimeException $error) {
            self::assertSame('updateGraph', $method);
            self::assertStringContainsString('Expected one row', $error->getMessage());
        }
        self::assertSame([15, 15], array_column($this->db->select('SELECT degrees_c FROM stations'), 'degrees_c'));
        self::assertNull($this->context->identityMap->get(WeatherStation::class, '1'));
        self::assertNull($this->context->snapshotMap->get(WeatherStation::class, '1'));
        self::assertFalse($reader->containsEntity(WeatherStation::class, 1));
    }

    public function testFlushCannotAcknowledgeAMissingRowAfterTheDirectWriteMissedIt(): void
    {
        $mapper = $this->writer();
        $station = $mapper->readStation(1);
        $this->db->delete('DELETE FROM stations WHERE id=1');
        $station->temperature = 15;
        $mapper->changeTemperature($station);
        $this->assertTracked($station, 12);
        $this->work->flush();
        $this->assertTracked($station, 12);
        $this->db->insert('INSERT INTO stations VALUES (1, 12)');
        $this->work->flush();
        $this->assertTracked($station, 15);
        self::assertSame(15, $this->degrees());
        self::assertSame(array_fill(0, 3, self::update(15)), $this->updates);
    }

    public function testFlushRollsBackAnUpdateThatHitsMoreThanOneRowForADeclaredId(): void
    {
        $this->db->update('DROP TABLE stations');
        $this->db->update('CREATE TABLE stations (id INTEGER, degrees_c INTEGER)');
        $this->db->insert('INSERT INTO stations VALUES (1, 12), (1, 13)');
        $mapper = $this->writer();
        $station = $mapper->readStation(1);
        $station->temperature = 15;
        try {
            $this->work->flush();
            self::fail('A graph write must not confirm two rows for one identity.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('changeTemperature', $error->getMessage());
        }
        $this->assertTracked($station, 12);
        self::assertSame([12, 13], array_column($this->db->select('SELECT degrees_c FROM stations ORDER BY degrees_c'), 'degrees_c'));
    }

    /** @dataProvider writeMethods */
    public function testChangedIdAfterSqlDoesNotPublishTheSnapshotAgainstEitherKey(string $method): void
    {
        $mapper = $this->writer(true);
        $station = $mapper->readStation(1);
        $other = $mapper->readStation(2);
        $station->temperature = 15;
        $this->db->setLogger(static function (string $kind) use ($station): void {
            if ($kind === 'update') {
                $station->id = 2;
            }
        });
        try {
            $mapper->{$method}($station);
            self::fail('A changed key must be reported.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(15, $this->degrees());
        self::assertNull($this->context->identityMap->get(WeatherStation::class, '1'));
        self::assertNull($this->context->snapshotMap->get(WeatherStation::class, '1'));
        $this->assertTracked($other, 20);
    }

    public function testAnInterruptedDirectWriteCannotLeaveAStaleLookupAfterAnUnexpectedCommit(): void
    {
        $writer = $this->writer();
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $reader = CachedStationRegistry::create($this->clients, $this->context, $cache);
        $station = $reader->readStation(1);
        $other = $reader->readStation(2);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $station->temperature = 15;
        $this->db->setLogger(static function (string $kind) use ($tx): void {
            if ($kind === 'update') {
                $tx->commit();
                $tx->beginTransaction();
            }
        });
        try {
            $writer->changeTemperature($station);
            self::fail('The direct write crossed transaction boundaries.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertTrue($tx->rollBack());
        self::assertSame(15, $this->degrees());
        self::assertNull($this->context->snapshotMap->get(WeatherStation::class, '1'));
        self::assertNull($this->context->identityMap->get(WeatherStation::class, '1'));
        $this->assertTracked($other, 20);
        self::assertFalse($reader->containsEntity(WeatherStation::class, 1));
        self::assertSame(15, $reader->readStation(1)->temperature);
    }

    public static function transactionOutcomes(): iterable
    {
        yield 'savepoint rollback' => ['rollBack', 'commit', 15];
        yield 'outer rollback' => ['commit', 'rollBack', 12];
        yield 'outer commit' => ['commit', 'commit', 18];
    }

    /** @dataProvider transactionOutcomes */
    public function testSnapshotsFollowSavepointsAndNeighbourCacheWaitsForCommit(string $inner, string $outer, int $expected): void
    {
        $writer = $this->writer();
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration(0));
        $reader = CachedStationRegistry::create($this->clients, $this->context, $cache);
        $station = $reader->readStation(1);
        $reader->readStation(2);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $station->temperature = 15;
        $writer->changeTemperature($station);
        $this->assertTracked($station, 15);
        $tx->beginTransaction();
        $station->temperature = 18;
        $writer->changeTemperature($station);
        $this->assertTracked($station, 18);
        $tx->{$inner}();
        $this->assertTracked($station, $inner === 'commit' ? 18 : 15);
        self::assertTrue($reader->containsEntity(WeatherStation::class, 1));
        $tx->{$outer}();
        $this->assertTracked($station, $expected);
        self::assertSame(18, $station->temperature);
        self::assertSame($outer === 'rollBack', $reader->containsEntity(WeatherStation::class, 1));
        self::assertTrue($reader->containsEntity(WeatherStation::class, 2));
        self::assertSame($expected, $this->degrees());
        $fresh = CachedStationRegistry::create($this->clients, new SessionContext(), $cache);
        self::assertSame($expected, $fresh->readStation(1)->temperature);
        self::assertSame([self::update(15), self::update(18)], $this->updates);
    }
}
