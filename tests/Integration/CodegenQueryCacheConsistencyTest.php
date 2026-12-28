<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayCacheStore;
use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\L2CacheDiagnostics;
use Archetype\Cache\L2CacheLogger;
use Archetype\Cache\L2CacheRuntime;
use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Integration\QueryCache\QueryCacheMapper;
use Test\Integration\QueryCache\QueryCacheRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenQueryCacheConsistencyTest extends TestCase
{
    private PdoClient $db;
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;
    private StatisticsCacheLogger $log;

    public static function setUpBeforeClass(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Integration\QueryCache" interface="Test\Integration\QueryCacheRepository">
  <select id="currentName" resultType="string" cacheTtl="300" cacheRegion="names">SELECT name FROM people WHERE id = #{id}</select>
  <select id="otherName" client="other" resultType="string" cacheTtl="300" cacheRegion="names">SELECT name FROM people WHERE id = #{id}</select>
  <select id="freshName" resultType="string" cacheTtl="300" cacheRegion="names" cacheMode="refresh">SELECT name FROM people WHERE id = #{id}</select>
  <select id="readName" resultType="string" cacheTtl="300" cacheRegion="names" cacheMode="get">SELECT name FROM people WHERE id = #{id}</select>
  <select id="putName" resultType="string" cacheTtl="300" cacheRegion="names" cacheMode="put">SELECT name FROM people WHERE id = #{id}</select>
  <select id="payload" resultType="string" cacheTtl="300" cacheRegion="list">SELECT hex(#{payload.value})</select>
  <select id="allNames" resultType="array" cacheTtl="300" cacheRegion="list">SELECT name FROM people ORDER BY id</select>
  <insert id="insertPeople" bulkParam="people">INSERT INTO people VALUES (#{people.id}, #{people.name})</insert>
  <update id="rename">UPDATE people SET name = #{name} WHERE id = 1</update>
  <update id="renameList" cacheEvictRegions="list">UPDATE people SET name = #{name} WHERE id = 1</update>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $this->clients = new ClientRegistry();
        $this->db = $this->database('original');
        $this->clients->register('default', fn() => $this->db);
        $this->clients->register('other', fn() => $this->database('other'));
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->log = new StatisticsCacheLogger();
    }

    private function database(string $name): PdoClient
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT)');
        $db->insert('INSERT INTO people VALUES (1, :name)', ['name' => $name]);
        return $db;
    }

    private function mapper(bool $shared = true): QueryCacheMapper
    {
        return QueryCacheRegistry::create($this->clients, new SessionContext(), $shared ? $this->cache : null, $this->log);
    }

    public static function stores(): iterable
    {
        yield 'local' => [false];
        yield 'shared' => [true];
    }

    /** @group security */
    public function testCustomFactoryChoosesOneScopeForStorageAndInvalidation(): void
    {
        $store = new ArrayCacheStore();
        $open = function (string $scope) use ($store): L2CacheFactory {
            $backend = new ArrayL2CacheFactory(new RegionsConfiguration(), $scope, $store);
            $factory = $this->createStub(L2CacheFactory::class);
            $factory->method('getRegionsConfiguration')->willReturn($backend->getRegionsConfiguration());
            $factory->method('getQueryRegion')->willReturnCallback($backend->getQueryRegion(...));
            $factory->method('getQueryRevisions')->willReturn($backend->getQueryRevisions());
            return $factory;
        };
        $other = new ClientRegistry();
        $other->register('default', fn() => $this->database('other'));
        $a = QueryCacheRegistry::create($this->clients, new SessionContext(), $open('0'));
        $b = QueryCacheRegistry::create($other, new SessionContext(), $open('00'), $this->log);
        self::assertSame('original', $a->currentName(1));
        self::assertSame('other', $b->currentName(1));
        $a->rename('updated');
        self::assertSame('updated', $a->currentName(1));
        self::assertSame('other', $b->currentName(1));
        self::assertSame(1, $this->log->summary()['hits']);
    }

    public function testZeroRegionLifetimeUsesTheStatementTtlAndPositiveLifetimeOverridesIt(): void
    {
        foreach ([0 => 300, 15 => 15] as $lifetime => $expected) {
            $store = $this->createMock(Region::class);
            $store->expects(self::once())->method('put')->with(self::anything(), self::anything(), $expected);
            $factory = $this->createStub(L2CacheFactory::class);
            $factory->method('getRegionsConfiguration')->willReturn(new RegionsConfiguration(90, ['names' => $lifetime]));
            $factory->method('getQueryRevisions')->willReturn($this->cache->getQueryRevisions());
            $factory->method('getQueryRegion')->willReturn($store);
            $mapper = QueryCacheRegistry::create($this->clients, new SessionContext(), $factory, $this->log);
            self::assertSame('original', $mapper->currentName(1));
        }
    }

    public function testNumericRegionSurvivesGenerationCachingDiagnosticsAndEviction(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Integration\NumericCache">
  <select id="currentName" resultType="string" cacheTtl="60" cacheRegion="0">SELECT name FROM people WHERE id = 1</select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $configuration = (new RegionsConfiguration(50))->withRegionLifetime('0', 15);
        $cache = new ArrayL2CacheFactory($configuration);
        $mapper = NumericCache\NumericCacheRegistry::create($this->clients, new SessionContext(), $cache, $this->log);
        $runtime = new L2CacheRuntime(['0' => $mapper], $cache, $this->log);
        self::assertSame(['0'], $runtime->names());
        self::assertSame(['0'], $runtime->queryCacheRegions());
        self::assertSame('original', $mapper->currentName());
        $this->db->update("UPDATE people SET name = 'changed' WHERE id = 1");
        self::assertSame('original', $mapper->currentName());
        $summary = (new L2CacheDiagnostics($runtime, $cache, $this->log))->summary();
        self::assertSame(1, $summary['regions']['0']['hits']);
        self::assertSame(15, $summary['regions']['0']['lifetime']);
        self::assertTrue($summary['regions']['0']['explicitLifetime']);
        $runtime->evictQueryRegions(['0']);
        self::assertSame('changed', $mapper->currentName());
    }

    /** @dataProvider stores */
    public function testStreamContentsCannotCollideWithAnotherStreamOrIntegerZero(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        self::assertSame('30', $mapper->payload(new QueryPayload(0)));
        foreach (["a\0b", "\xff", 'last'] as $bytes) {
            foreach ([false, true] as $typed) {
                $stream = fopen('php://memory', 'w+b');
                fwrite($stream, $bytes);
                rewind($stream);
                try {
                    self::assertSame(strtoupper(bin2hex($bytes)), $mapper->payload(new QueryPayload($typed ? [$stream, 'stream'] : $stream)));
                    self::assertSame(strlen($bytes), ftell($stream));
                } finally {
                    fclose($stream);
                }
            }
        }

        self::assertSame('30', $mapper->payload(new QueryPayload(0)));
        self::assertSame(1, $this->log->summary()['hits']);
    }

    /** @dataProvider stores */
    public function testClosedStreamCannotReturnTheCachedResultOfIntegerZero(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        self::assertSame('30', $mapper->payload(new QueryPayload(0)));
        $stream = fopen('php://memory', 'w+b');
        fclose($stream);
        $this->expectException(\InvalidArgumentException::class);
        $mapper->payload(new QueryPayload($stream));
    }

    /** @dataProvider stores */
    public function testIdenticalSqlOnDifferentClientsCannotShareRows(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        self::assertSame('original', $mapper->currentName(1));
        self::assertSame('other', $mapper->otherName(1));
        self::assertSame('original', $mapper->currentName(1));
        self::assertSame(1, $this->log->summary()['hits']);
    }

    /** @dataProvider stores */
    public function testAnEarlierAfterCommitObserverSeesCommittedRows(bool $shared): void
    {
        $writer = $this->mapper($shared);
        $reader = $shared ? $this->mapper() : $writer;
        self::assertSame('original', $reader->currentName(1));
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $seen = [];
        $tx->addAfterCommitCallback(static function () use ($reader, &$seen): void {
            $seen[] = $reader->currentName(1);
        });
        $tx->beginTransaction();
        $writer->rename('changed');
        $tx->commit();
        self::assertSame([], $seen);
        $tx->commit();
        self::assertSame(['changed'], $seen);
        self::assertSame('changed', $reader->currentName(1));
    }

    /** @dataProvider stores */
    public function testTransactionSeesOwnWriteAndCannotRefreshCacheWithRolledBackRow(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        self::assertSame('original', $mapper->currentName(1));
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $mapper->rename('pending');
            self::assertSame('pending', $mapper->currentName(1));
            self::assertSame('pending', $mapper->freshName(1));
            self::assertSame([['name' => 'pending']], $mapper->allNames());
        } finally {
            $tx->rollBack();
        }
        self::assertSame('original', $mapper->currentName(1));
        self::assertSame([['name' => 'original']], $mapper->allNames());
        self::assertSame(1, $this->log->summary()['hits']);
        self::assertSame(2, $this->log->summary()['puts']);
    }

    /** @dataProvider stores */
    public function testColdReadBeforeRollbackIsNotPublished(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->rename('pending');
        self::assertSame('pending', $mapper->currentName(1));
        $tx->rollBack();
        $reader = $shared ? $this->mapper() : $mapper;
        self::assertSame('original', $reader->currentName(1));
        self::assertSame(1, $this->log->summary()['puts']);
    }

    /** @dataProvider stores */
    public function testPartiallyCommittedBulkWriteDoesNotLeaveStaleRows(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        self::assertSame([['name' => 'original']], $mapper->allNames());
        try {
            $mapper->insertPeople([['id' => 2, 'name' => 'added'], ['id' => 1, 'name' => 'duplicate']]);
            self::fail('Expected a duplicate primary key');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame([['name' => 'original'], ['name' => 'added']], $mapper->allNames());
        self::assertSame(1, $this->log->regionSummary('list')['regionEvictions']);
    }

    public function testRolledBackPartialBatchDoesNotEvict(): void
    {
        $mapper = $this->mapper();
        $mapper->allNames();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $mapper->insertPeople([['id' => 2, 'name' => 'added'], ['id' => 1, 'name' => 'duplicate']]);
            self::fail('Expected a duplicate primary key');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        } finally {
            $tx->rollBack();
        }
        self::assertSame([['name' => 'original']], $mapper->allNames());
        self::assertSame(0, $this->log->regionSummary('list')['regionEvictions']);
        self::assertSame(1, $this->log->regionSummary('list')['hits']);
    }

    public static function incompleteTransactions(): iterable
    {
        yield 'no hooks' => [TransactionExecutor::class, 'transaction hooks'];
        yield 'no scope' => [TransactionHookExecutor::class, 'outer transaction scope'];
    }

    /** @dataProvider incompleteTransactions */
    public function testIncompleteTransactionRejectsWriteBeforeSql(string $type, string $reason): void
    {
        $tx = $this->createStub($type);
        $tx->method('getLevel')->willReturn(1);
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($tx);
        $client->expects(self::never())->method('update');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $mapper = QueryCacheRegistry::create($clients, new SessionContext(), $this->cache);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($reason);
        $mapper->rename('uncommitted');
    }

    /** @dataProvider stores */
    public function testEvictionReleasesRowsInALongLivedArrayStore(bool $shared): void
    {
        $key = null;
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('put')->willReturnCallback(static function (string $region, string $storedKey) use (&$key): void {
            $key = $storedKey;
        });
        $reader = QueryCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $logger);
        $writer = $shared ? $this->mapper() : $reader;
        $region = $this->cache->getQueryRegion('list');
        $rows = $reader->allNames();
        self::assertIsString($key);
        self::assertSame($rows, $region->get($key)['rows']);

        $writer->evictQueryRegions(['list']);
        self::assertNull($region->get($key), 'Eviction left the old rows in the array cache');
    }

    /** @dataProvider stores */
    public function testMutableObjectsInCustomResultsDoNotLeakBetweenCalls(bool $shared): void
    {
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($this->db->getTransactionManager());
        $client->expects(self::exactly(2))->method('select')->willReturnCallback(
            static fn(): array => [['name' => (object)['value' => 'original']]],
        );
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $reader = QueryCacheRegistry::create($clients, new SessionContext(), $shared ? $this->cache : null);
        $first = $reader->allNames()[0]['name'];
        $first->value = 'modified';
        self::assertSame('original', $reader->allNames()[0]['name']->value);
    }

    /** @dataProvider stores */
    public function testOnlyTheRequestedRegionIsEvicted(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        $mapper->currentName(1);
        $mapper->allNames();
        $mapper->renameList('changed');
        self::assertSame('original', $mapper->currentName(1));
        self::assertSame([['name' => 'changed']], $mapper->allNames());
        self::assertSame(1, $this->log->summary()['hits']);
    }

    /** @dataProvider stores */
    public function testRejectedSavepointCannotBroadenPendingInvalidation(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        $mapper->currentName(1);
        $mapper->allNames();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->renameList('outer');
        $tx->beginTransaction();
        $mapper->rename('inner');
        $tx->rollBack();
        $tx->commit();
        self::assertSame(0, $this->log->regionSummary('names')['regionEvictions']);
        self::assertSame(1, $this->log->regionSummary('list')['regionEvictions']);
        self::assertSame('original', $mapper->currentName(1));
        self::assertSame([['name' => 'outer']], $mapper->allNames());
    }

    /** @dataProvider stores */
    public function testLateReadCannotRepopulateARegionAfterAWrite(bool $shared): void
    {
        $reader = $this->mapper($shared);
        $writer = $shared ? $this->mapper() : $reader;
        // Interleave a write after fetchAll() but before the caller receives the old rows.
        $this->db->setLogger(function () use ($writer): void {
            $this->db->setLogger(null);
            $writer->rename('new');
        });
        self::assertSame('original', $reader->currentName(1));
        self::assertSame('new', $reader->currentName(1));
        self::assertSame('new', $reader->currentName(1));
        self::assertSame(1, $this->log->summary()['hits']);
    }

    public static function readsDuringAutocommit(): iterable
    {
        yield 'normal' => ['currentName'];
        yield 'get' => ['readName'];
        yield 'put' => ['putName'];
        yield 'refresh' => ['freshName'];
    }

    /**
     * @group security
     * @dataProvider readsDuringAutocommit
     */
    public function testAutocommitLoggerReadsTheUpdatedRowWithoutFillingTheCache(string $method): void
    {
        $store = new ArrayCacheStore();
        $config = new RegionsConfiguration();
        $this->cache = new ArrayL2CacheFactory($config, 'app', $store);
        $writer = $this->mapper();
        $reader = QueryCacheRegistry::create(
            $this->clients, new SessionContext(), new ArrayL2CacheFactory($config, 'app', $store), $this->log,
        );
        $sql = $seen = [];
        $record = static function (string $kind) use (&$sql): void {
            $sql[] = $kind;
        };
        $this->db->setLogger(function (string $kind) use ($record, $reader, $method, &$seen): void {
            $record($kind);
            if ($kind === 'update') {
                // The client suppresses recursive calls to the same logger.
                $this->db->setLogger($record);
                $seen = [$reader->$method(1), $this->log->regionSummary('names')];
            }
        });
        self::assertSame('original', $reader->currentName(1));
        self::assertSame('original', $writer->currentName(1));
        self::assertSame(['select'], $sql);
        $before = $this->log->regionSummary('names');

        self::assertSame(1, $writer->rename('changed'));
        self::assertSame(['changed', $before], $seen);
        self::assertSame(['select', 'update', 'select'], $sql);
        self::assertSame(1, $this->log->regionSummary('names')['regionEvictions']);

        self::assertSame('changed', $this->mapper()->currentName(1));
        self::assertSame('changed', $reader->currentName(1));
        self::assertSame(['select', 'update', 'select', 'select'], $sql);
        self::assertSame(2, $this->log->regionSummary('names')['puts']);
        self::assertSame(2, $this->log->regionSummary('names')['hits']);
    }

    public function testQueryLoggingFailureCannotPreventInvalidationAfterAutocommit(): void
    {
        $mapper = $this->mapper();
        self::assertSame('original', $mapper->currentName(1));
        $this->db->setLogger(static function (string $action): void {
            if ($action === 'update') {
                throw new \RuntimeException('Sink unavailable');
            }
        });
        self::assertSame(1, $mapper->rename('published'));
        self::assertSame('published', $mapper->currentName(1));
    }

    public function testLostAutocommitReplyCannotLeaveACommittedRowCached(): void
    {
        $reader = $this->mapper();
        self::assertSame('original', $reader->currentName(1));
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn($this->db->getTransactionManager());
        $client->expects(self::once())->method('update')->willReturnCallback(function (string $sql, array $bind): never {
            $this->db->update($sql, $bind);
            throw new \RuntimeException('Lost reply');
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $writer = QueryCacheRegistry::create($clients, new SessionContext(), $this->cache);
        try {
            $writer->rename('committed');
            self::fail('The client error should reach the caller');
        } catch (\RuntimeException $error) {
            self::assertSame('Lost reply', $error->getMessage());
        }
        self::assertSame('committed', $reader->currentName(1));
    }

    /** @group security */
    public function testUnconfirmedRollbackDiscardsTheOldRevisionAndAllowsNewHits(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT)");
        $pdo->exec("INSERT INTO people VALUES (1, 'original')");
        $this->db = new PdoClient(new SqliteAccess([]), pdoFactory: static fn() => $pdo);
        $reader = $this->mapper();
        self::assertSame('original', $reader->currentName(1));
        $tx = $this->db->getTransactionManager();
        self::assertTrue($tx->beginTransaction());
        self::assertSame(1, $this->mapper()->rename('committed'));
        // Simulate a commit outside the executor. Neither completion hook runs.
        self::assertTrue($pdo->commit());
        self::assertFalse($tx->rollBack());
        self::assertSame('committed', $reader->currentName(1));
        self::assertSame('committed', $this->mapper()->currentName(1));
        self::assertSame(2, $this->log->summary()['puts']);
        self::assertSame(1, $this->log->summary()['hits']);
    }

    public function testFailingRegionLoggerDoesNotInterruptOtherInvalidations(): void
    {
        $reader = $this->mapper();
        self::assertSame('original', $reader->currentName(1));
        self::assertSame([['name' => 'original']], $reader->allNames());
        $events = [];
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('evictRegion')->willReturnCallback(static function (string $region) use (&$events): never {
            $events[] = $region;
            throw new \RuntimeException('Sink unavailable');
        });
        $writer = QueryCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $logger);
        self::assertSame(1, $writer->rename('updated'));
        self::assertSame('updated', $reader->currentName(1));
        self::assertSame([['name' => 'updated']], $reader->allNames());
        self::assertSame(['list', 'names'], $events);
    }

    public function testFailingCacheStatisticsDoNotChangeTheReadOrDisableTheCache(): void
    {
        $logger = $this->createMock(L2CacheLogger::class);
        foreach (['hit', 'miss', 'put'] as $event) {
            $logger->expects(self::once())->method($event)->willThrowException(new \RuntimeException('Sink unavailable'));
        }
        $reader = QueryCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $logger);
        self::assertSame('original', $reader->currentName(1));
        $this->db->update("UPDATE people SET name = 'outside the mapper'");
        self::assertSame('original', $reader->currentName(1));
    }

    public function testSuccessiveInvalidationsWithinOneSecondEachDiscardOlderResults(): void
    {
        $reader = $this->mapper();
        $writer = $this->mapper();
        foreach (['first', 'second', 'third', 'fourth'] as $name) {
            $writer->rename($name);
            self::assertSame($name, $reader->currentName(1));
            self::assertSame($name, $reader->currentName(1));
        }
        self::assertSame(4, $this->log->summary()['hits']);
    }

    /** @dataProvider stores */
    public function testCacheModeControlsReadsAndWritesIndependently(bool $shared): void
    {
        $mapper = $this->mapper($shared);
        self::assertSame('original', $mapper->readName(1));
        self::assertSame(0, $this->log->summary()['puts']);
        $this->db->update("UPDATE people SET name = 'changed'");
        self::assertSame('changed', $mapper->currentName(1));
        $this->db->update("UPDATE people SET name = 'changed again'");
        self::assertSame('changed', $mapper->readName(1));
        self::assertSame('changed again', $mapper->putName(1));
        self::assertSame('changed again', $mapper->readName(1));
        $this->db->update("UPDATE people SET name = 'last'");
        self::assertSame('last', $mapper->freshName(1));
        self::assertSame('last', $mapper->currentName(1));
        self::assertSame(3, $this->log->summary()['puts']);
        self::assertSame(3, $this->log->summary()['hits']);
    }

    public function testReleasedAndReusedSavepointsDeduplicateOnlyLiveInvalidations(): void
    {
        $mapper = $this->mapper();
        $mapper->currentName(1);
        $mapper->allNames();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $mapper->rename('discarded');
        $tx->rollBack();
        $tx->beginTransaction();
        $mapper->rename('released');
        $tx->commit();
        $mapper->rename('outer');
        $mapper->renameList('last');
        self::assertSame(0, $this->log->summary()['regionEvictions']);
        $tx->commit();
        self::assertSame(1, $this->log->regionSummary('names')['regionEvictions']);
        self::assertSame(1, $this->log->regionSummary('list')['regionEvictions']);
        self::assertSame('last', $this->mapper()->currentName(1));
        self::assertSame([['name' => 'last']], $mapper->allNames());
    }

    public function testLosingOnlyTheRevisionCannotReviveAnOldEntry(): void
    {
        $store = new ArrayCacheStore();
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration(), 'app', $store);
        $reader = $this->mapper();
        self::assertSame('original', $reader->currentName(1));
        $this->db->update("UPDATE people SET name = 'committed' WHERE id = 1");
        self::assertSame('original', $reader->currentName(1));
        unset($store->queryRevisions['app']['names']);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration(), 'app', $store);
        self::assertSame('committed', $this->mapper()->currentName(1));
        self::assertSame('committed', $reader->currentName(1));
        self::assertSame(2, $this->log->summary()['hits']);
    }
}

final readonly class QueryPayload
{
    public function __construct(public mixed $value) {}
}

interface QueryCacheRepository
{
    public function currentName(int $id): string;
    public function otherName(int $id): string;
    public function freshName(int $id): string;
    public function readName(int $id): string;
    public function putName(int $id): string;
    public function payload(QueryPayload $payload): string;
    public function allNames(): array;
    public function insertPeople(array $people): int;
    public function rename(string $name): int;
    public function renameList(string $name): int;
}
