<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayCacheStore;
use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\Lock;
use Archetype\Cache\MemcachedL2CacheFactory;
use Archetype\Cache\MemcachedMetaClient;
use Archetype\Cache\RedisL2CacheFactory;
use Archetype\Cache\RedisRegion;
use Archetype\Cache\RegionKeySpace;
use Archetype\Cache\RegionPersister;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\CachePublication;
use Test\Support\CollectionOwners;
use Test\Support\CollectionUpsert;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class L2CacheBackendCompatibilityIntegrationTest extends TestCase
{
    private string $revisions;

    protected function setUp(): void
    {
        $this->revisions = sys_get_temp_dir() . '/archetype-revisions-' . bin2hex(random_bytes(8));
        mkdir($this->revisions, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->revisions . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->revisions);
    }

    public function testArrayBackendImplementsCanonicalRegionSemantics(): void
    {
        $factory = new ArrayL2CacheFactory(
            new RegionsConfiguration(45),
            $this->namespace('array'),
            lockLifetime: 5,
            lockWaitTimeoutMs: 15,
            lockRetryDelayUs: 200
        );

        $this->assertCanonicalBackendSemantics($factory);
    }

    public function testSharingAnArrayStorePreservesRegionIsolationAndLockOwnership(): void
    {
        $store = new ArrayCacheStore();
        $config = new RegionsConfiguration();
        $a = new ArrayL2CacheFactory($config, 'first', $store, lockWaitTimeoutMs: 0);
        $b = new ArrayL2CacheFactory($config, 'first', $store, lockWaitTimeoutMs: 0);
        $other = new ArrayL2CacheFactory($config, 'second', $store, lockWaitTimeoutMs: 0);
        $writer = $a->getEntityRegion('items');
        $reader = $b->getEntityRegion('items');
        $isolated = $other->getEntityRegion('items');
        $writer->put('01', 'first', 0);
        $writer->put('1', 'another', 0);
        $isolated->put('01', 'second', 0);
        self::assertSame('first', $reader->get('01'));
        self::assertSame('another', $reader->get('1'));
        $old = $writer->lock('01');
        $reader->evictAll();
        self::assertNull($writer->get('01'));
        self::assertSame('second', $isolated->get('01'));
        $new = $reader->lock('01');
        $writer->unlock('01', $old);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Failed to acquire cache lock');
            $writer->lock('01');
        } finally {
            $reader->unlock('01', $new);
        }
    }

    public function testRedisBackendImplementsCanonicalRegionSemantics(): void
    {
        $factory = new RedisL2CacheFactory(
            $this->connectRedis(),
            new RegionsConfiguration(45),
            $this->namespace('redis'),
            lockLifetime: 5,
            lockWaitTimeoutMs: 15,
            lockRetryDelayUs: 200,
            queryRevisionDirectory: $this->revisions,
        );

        $this->assertCanonicalBackendSemantics($factory);
    }

    /**
     * @group security
     * @requires extension redis
     */
    public function testRedisFactoryRefusesAutomaticDeserialization(): void
    {
        $redis = new \Redis();
        $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERIALIZER_NONE');
        new RedisL2CacheFactory($redis, new RegionsConfiguration(), 'users');
    }

    /**
     * @group security
     * @requires extension redis
     */
    public function testRedisRegionChecksTheSharedClientAgainBeforeReading(): void
    {
        $redis = new \Redis();
        $region = new RedisRegion($redis, 'users', 'entity', 'users');
        $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SERIALIZER_NONE');
        $region->get('item');
    }

    public function testMemcachedBackendImplementsCanonicalRegionSemantics(): void
    {
        $factory = new MemcachedL2CacheFactory(
            $this->connectMemcached(),
            new RegionsConfiguration(45),
            $this->namespace('memcached'),
            lockLifetime: 5,
            lockWaitTimeoutMs: 15,
            lockRetryDelayUs: 200,
            queryRevisionDirectory: $this->revisions,
        );

        $this->assertCanonicalBackendSemantics($factory);
    }

    public static function sharedBackends(): iterable
    {
        yield 'Redis' => [\Redis::class, RedisL2CacheFactory::class];
        yield 'Memcached' => [MemcachedMetaClient::class, MemcachedL2CacheFactory::class];
    }

    public static function allStores(): iterable
    {
        yield 'array' => [ArrayCacheStore::class, ArrayL2CacheFactory::class];
        yield from self::sharedBackends();
    }

    public static function queryStores(): iterable
    {
        yield 'local' => [null, null];
        yield from self::allStores();
    }

    /** @dataProvider queryStores */
    public function testStaticAndRawQueriesShareOnlyIdenticalInputs(?string $backend, ?string $factory): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\BinaryQueries">
              <select id="fixed" resultType="array" cacheTtl="60">SELECT #{v} AS sample</select>
              <select id="fragment" resultType="array" cacheTtl="60" textSubstitution="raw">SELECT #{v} AS ${column}</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $calls = [];
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
        $client->method('select')->willReturnCallback(
            static function (string $sql, array $bind) use (&$calls): array {
                $calls[] = [$sql, $bind];
                return [['sample' => $bind['v'], 'call' => count($calls)]];
            },
        );
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $log = new StatisticsCacheLogger();
        $store = new ArrayCacheStore();
        $namespace = $this->namespace('binary');
        $open = fn() => match ($backend) {
            null => null,
            ArrayCacheStore::class => new ArrayL2CacheFactory(new RegionsConfiguration(), $namespace, $store),
            default => $this->connectedFactory($backend, $factory, $namespace),
        };
        $cache = $open();
        $value = "A\0\xff";
        $column = "sample /* a\0b */";
        if ($cache !== null) {
            $region = 'Test\Integration\BinaryQueries';
            $oldKey = hash('xxh128', "default\0{$region}\0SELECT :v AS sample\0" . serialize(['v' => $value]));
            $cache->getQueryRegion($region)->put($oldKey, [
                'stamp' => $cache->getQueryRevisions()->current($region),
                'rows' => [['sample' => 'legacy']],
            ], 60);
        }
        $first = BinaryQueries\BinaryQueriesRegistry::create($clients, new SessionContext(), $cache, $log);
        $peer = $cache === null ? $first
            : BinaryQueries\BinaryQueriesRegistry::create($clients, new SessionContext(), $open(), $log);
        $a = [['sample' => $value, 'call' => 1]];
        $b = [['sample' => $value, 'call' => 2]];
        self::assertSame($a, $first->fixed($value));
        self::assertSame($b, $peer->fragment(v: $value, column: $column));
        self::assertSame($a, $peer->fragment(v: $value, column: 'sample'));
        self::assertSame($b, $first->fragment(v: $value, column: $column));
        self::assertSame([
            ['SELECT :v AS sample', ['v' => $value]],
            ['SELECT :v AS ' . $column, ['v' => $value]],
        ], $calls);
        self::assertSame(2, $log->summary()['misses']);
        self::assertSame(2, $log->summary()['puts']);
        self::assertSame(2, $log->summary()['hits']);
    }

    /** @dataProvider allStores */
    public function testIndependentDatabasesAndReconnectedReaders(string $backend, string $factory): void
    {
        $store = new ArrayCacheStore();
        $open = fn(string $namespace) => $backend === ArrayCacheStore::class
            ? new ArrayL2CacheFactory(new RegionsConfiguration(), $namespace, $store)
            : $this->connectedFactory($backend, $factory, $namespace);
        $scope = $this->namespace('source');
        $first = $open($scope);
        $peer = $open(" $scope ");
        $other = $open($this->namespace('other'));
        $this->assertIndependentRegions($first, $peer, $other);

        $writes = $reads = $elsewhere = [];
        $dsn = 'sqlite:' . $this->revisions . '/people.db';
        [$clients, $db] = $this->queryClients($writes, $dsn);
        [$reconnected] = $this->queryClients($reads, $dsn, seed: false);
        [$different, $second] = $this->queryClients($elsewhere);
        $second->update("UPDATE people SET name = 'unrelated' WHERE id = 1");
        self::assertSame([['name' => 'first']], $db->select('SELECT name FROM people WHERE id = 1'));
        self::assertSame([['name' => 'unrelated']], $second->select('SELECT name FROM people WHERE id = 1'));
        $writes = $elsewhere = [];

        $writer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $first);
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($reconnected, new SessionContext(), $peer);
        $isolated = BackendLifecycle\BackendLifecycleRegistry::create($different, new SessionContext(), $other);
        self::assertSame('first', $writer->currentName());
        self::assertSame('unrelated', $isolated->currentName());
        self::assertSame('first', $reader->currentName());
        self::assertSame(['select'], $writes);
        self::assertSame([], $reads);

        $untouched = $other->getQueryRevisions()->current('0');
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $writer->rename();
        self::assertSame('second', $writer->currentName());
        self::assertSame('unrelated', $isolated->currentName());
        $tx->rollBack();
        self::assertSame('first', $reader->currentName());
        self::assertSame([], $reads);

        $tx->beginTransaction();
        $writer->rename();
        $tx->commit();
        self::assertSame('second', $reader->currentName());
        self::assertSame('second', $writer->currentName());
        self::assertSame(['select'], $reads);
        $writer->evictQueryRegions(['0']);
        self::assertSame('second', $reader->currentName());
        self::assertSame(['select', 'select'], $reads);
        self::assertSame(['select', 'update', 'select', 'update'], $writes);
        self::assertSame('unrelated', $isolated->currentName());
        self::assertSame($untouched, $other->getQueryRevisions()->current('0'));
        self::assertSame(['select'], $elsewhere);
    }

    private function assertIndependentRegions(L2CacheFactory $first, L2CacheFactory $peer, L2CacheFactory $other): void
    {
        foreach (['getEntityRegion', 'getCollectionRegion'] as $get) {
            $a = $first->$get('items');
            $b = $other->$get('items');
            $a->put('1', 'first', 60);
            $b->put('1', 'other', 60);
            self::assertSame('first', $peer->$get('items')->get('1'));
            $lockA = $a->lock('1');
            $lockB = $b->lock('1');
            $b->unlock('1', $lockB);
            $a->unlock('1', $lockA);
            $peer->$get('items')->evictAll();
            self::assertNull($a->get('1'));
            self::assertSame('other', $b->get('1'));
        }
    }

    /**
     * @group security
     * @dataProvider sharedBackends
     */
    public function testCollectionOwnersAcrossIndependentConnections(string $backend, string $factory): void
    {
        foreach (['owners' => false, 'floats' => true] as $prefix => $floatBatch) {
            $namespace = $this->namespace($prefix);
            CollectionOwners::checkMove(
                $this->connectedFactory($backend, $factory, $namespace),
                $this->connectedFactory($backend, $factory, $namespace),
                $floatBatch,
            );
        }
    }

    /**
     * @group security
     * @dataProvider sharedBackends
     */
    public function testBatchComparisonAcrossIndependentConnections(string $backend, string $factory): void
    {
        foreach (['INTEGER' => [1, '01'], 'TEXT COLLATE NOCASE' => ['APR', 'apr']] as $type => [$stored, $alternate]) {
            $db = new PdoClient(new SqliteAccess([]));
            $db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key)');
            $db->update("CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key $type)");
            $namespace = $this->namespace('comparison');
            CollectionOwners::checkBatchComparison(
                $db,
                $this->connectedFactory($backend, $factory, $namespace),
                $this->connectedFactory($backend, $factory, $namespace),
                $stored, $alternate, true,
            );
        }
    }

    /**
     * @group security
     * @dataProvider sharedBackends
     */
    public function testCompositeFloatBatchAcrossIndependentConnections(string $backend, string $factory): void
    {
        $namespace = $this->namespace('rated');
        CollectionOwners::checkRatedBatch(
            new PdoClient(new SqliteAccess([])),
            $this->connectedFactory($backend, $factory, $namespace),
            $this->connectedFactory($backend, $factory, $namespace),
            'TEXT COLLATE NOCASE', 'apr', true,
        );
    }

    /** @dataProvider sharedBackends */
    public function testCollectionUpsertAcrossIndependentConnections(string $backend, string $factory): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        CollectionUpsert::seed($clients);
        $namespace = $this->namespace('upsert');
        CollectionUpsert::checkAlternateKey(
            $clients,
            $this->connectedFactory($backend, $factory, $namespace),
            $this->connectedFactory($backend, $factory, $namespace),
        );
    }

    /** @dataProvider sharedBackends */
    public function testPublicationAcrossIndependentConnections(string $backend, string $factory): void
    {
        $registry = CachePublication::registry();
        foreach (CachePublication::scenarios() as $index => [$operation, $finish]) {
            $access = new SqliteAccess([], 'sqlite:' . $this->revisions . "/test-{$index}.db");
            $db = new PdoClient($access);
            CachePublication::seed($db);
            $namespace = $this->namespace("publication-{$index}");
            $case = new CachePublication(
                $db, new PdoClient($access),
                $this->connectedFactory($backend, $factory, $namespace),
                $this->connectedFactory($backend, $factory, $namespace),
                $registry,
            );
            $case->check($operation, $finish);
        }
    }

    /** @dataProvider sharedBackends */
    public function testReadFallbackAndRecoveryAfterAMissedInvalidation(string $backend, string $factory): void
    {
        $namespace = $this->namespace('reconnect');
        $online = fn() => $this->connectedFactory($backend, $factory, $namespace);
        $operations = [];
        [$clients, $db] = $this->queryClients($operations);
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $online());
        $client = new $backend();
        $offline = new $factory($client, new RegionsConfiguration(), $namespace, queryRevisionDirectory: $this->revisions);
        $writer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $offline);
        self::assertSame('first', $reader->currentName());
        self::assertSame('first', $reader->currentName());
        self::assertSame('first', $writer->currentName());
        self::assertSame(['rowCount' => 1], $writer->rename());
        self::assertSame('second', $writer->currentName());
        self::assertSame(['select', 'select', 'update', 'select'], $operations);

        // A new worker may read before the writer reconnects or can retry anything.
        $peer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $online());
        $operations = [];
        self::assertSame('second', $peer->currentName());
        self::assertSame('second', $reader->currentName());

        $db->update("UPDATE people SET name = 'third' WHERE id = 1");
        self::assertSame('second', $reader->currentName());
        $writer->evictQueryRegions(['0']);
        self::assertSame('third', $reader->currentName());
        self::assertSame(['select', 'update', 'select'], $operations);

        $tx = $db->getTransactionManager();
        $operations = [];
        $tx->beginTransaction();
        $tx->beginTransaction();
        $writer->rename();
        $tx->rollBack();
        $tx->commit();
        self::assertSame('third', $peer->currentName());
        self::assertSame(['update'], $operations);

        $operations = [];
        $tx->beginTransaction();
        $seen = [];
        $tx->addAfterCommitCallback(static function () use ($peer, &$seen): void {
            $seen[] = $peer->currentName();
        });
        $tx->beginTransaction();
        $writer->rename();
        $tx->commit();
        self::assertSame([], $seen);
        $tx->commit();
        self::assertSame(['second'], $seen);
        if ($client instanceof \Redis) {
            $this->connectRedis($client);
        } else {
            $this->connectMemcached($client);
        }
        self::assertSame('second', $writer->currentName());
        self::assertSame(['update', 'select'], $operations);
    }

    /** @dataProvider sharedBackends */
    public function testQueryCacheRequiresAnExplicitSharedDirectory(string $backend, string $factory): void
    {
        $client = $backend === \Redis::class ? $this->connectRedis() : $this->connectMemcached();
        $cache = new $factory($client, new RegionsConfiguration(), $this->namespace('unconfigured'));
        self::assertInstanceOf(ConcurrentRegion::class, $cache->getEntityRegion('people'));
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('queryRevisionDirectory');
        $cache->getQueryRevisions();
    }

    /** @dataProvider sharedBackends */
    public function testInaccessibleRevisionsBypassTheCacheAndRejectDmlBeforeSql(string $backend, string $factory): void
    {
        [$cache] = $this->queryFactories($backend, $factory);
        $operations = [];
        [$clients] = $this->queryClients($operations);
        $mapper = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $cache);
        self::assertSame('first', $mapper->currentName());
        $operations = [];
        rename($this->revisions, $this->revisions . '.away');
        try {
            self::assertSame('first', $mapper->currentName());
            $mapper->rename();
            self::fail('Write succeeded without reserving invalidation');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('revision directory', $error->getMessage());
        } finally {
            rename($this->revisions . '.away', $this->revisions);
        }
        self::assertSame('first', $mapper->currentName());
        self::assertSame(['select'], $operations);
    }

    /**
     * @group security
     * @dataProvider sharedBackends
     */
    public function testUnsafeRevisionBypassesBothCacheLookupAndPublication(string $backend, string $factory): void
    {
        [$cache] = $this->queryFactories($backend, $factory);
        $operations = [];
        [$clients, $db] = $this->queryClients($operations);
        $log = new StatisticsCacheLogger();
        $mapper = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $cache, $log);
        self::assertSame('first', $mapper->currentName());
        $db->update("UPDATE people SET name = 'outside'");
        self::assertSame('first', $mapper->currentName());
        self::assertSame(['select', 'update'], $operations);
        $stats = $log->summary();
        self::assertSame(1, $stats['hits']);
        $files = glob($this->revisions . '/*.revision');
        self::assertCount(1, $files);
        self::assertTrue(chmod($files[0], 0664));
        $operations = [];
        self::assertSame('outside', $mapper->currentName());
        self::assertSame('outside', $mapper->currentName());
        self::assertSame(['select', 'select'], $operations);
        self::assertSame($stats, $log->summary());

        // Start with a fresh revision before serving the externally changed data.
        self::assertTrue(unlink($files[0]));
        self::assertSame('outside', $mapper->currentName());
        self::assertSame('outside', $mapper->currentName());
        self::assertSame(['select', 'select', 'select'], $operations);
        self::assertSame(2, $log->summary()['hits']);
    }

    /**
     * @group security
     * @dataProvider sharedBackends
     */
    public function testUnsafeRevisionPreventsDmlAndManualEviction(string $backend, string $factory): void
    {
        [$cache] = $this->queryFactories($backend, $factory);
        $operations = [];
        [$clients, $db] = $this->queryClients($operations);
        $log = new StatisticsCacheLogger();
        $mapper = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $cache, $log);
        self::assertSame('first', $mapper->currentName());
        $files = glob($this->revisions . '/*.revision');
        self::assertCount(1, $files);
        self::assertTrue(chmod($files[0], 0602));
        $operations = [];
        $tx = $db->getTransactionManager();
        $refused = [];
        foreach (['autocommit', 'transaction', 'manual'] as $kind) {
            if ($kind === 'transaction') {
                $tx->beginTransaction();
            }
            try {
                if ($kind === 'manual') {
                    $mapper->evictQueryRegions(['0']);
                } else {
                    $mapper->rename();
                }
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('revision file', $error->getMessage());
                $refused[] = $kind;
            } finally {
                if ($kind === 'transaction') {
                    $tx->rollBack();
                }
            }
        }
        self::assertSame([], $operations);
        self::assertSame(['autocommit', 'transaction', 'manual'], $refused);
        self::assertSame(0, $log->summary()['regionEvictions']);
        self::assertSame([['name' => 'first']], $db->select('SELECT name FROM people'));
        self::assertTrue(chmod($files[0], 0600));
        $mapper->evictQueryRegions(['0']);
        self::assertSame(['rowCount' => 1], $mapper->rename());
        self::assertSame('second', $mapper->currentName());
        self::assertSame(['select', 'update', 'select'], $operations);
        self::assertSame(2, $log->summary()['regionEvictions']);
    }

    /** @dataProvider sharedBackends */
    public function testAnOfflineWriteDuringSelectRejectsItsLateCacheFill(string $backend, string $factory): void
    {
        [$online, $offline] = $this->queryFactories($backend, $factory);
        $operations = [];
        [$clients, $db] = $this->queryClients($operations);
        $log = new StatisticsCacheLogger();
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $online, $log);
        $writer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $offline);
        $db->setLogger(static function () use ($db, $writer): void {
            $db->setLogger(null);
            $writer->rename();
        });
        self::assertSame('first', $reader->currentName());
        self::assertSame('second', $reader->currentName());
        self::assertSame('second', $reader->currentName());
        self::assertSame(1, $log->summary()['hits']);
    }

    /** @dataProvider sharedBackends */
    public function testPeerReadsTheDatabaseWithoutFillingAnActiveWritersRegion(string $backend, string $factory): void
    {
        [$online, $offline] = $this->queryFactories($backend, $factory);
        $reads = $writes = [];
        $dsn = 'sqlite:' . $this->revisions . '/people.db';
        [$clients, $db] = $this->queryClients($writes, $dsn);
        [$peers] = $this->queryClients($reads, $dsn, seed: false);
        $log = new StatisticsCacheLogger();
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($peers, new SessionContext(), $online, $log);
        $writer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $offline);
        self::assertSame('first', $reader->currentName());
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $writer->rename();
        $writer->rename();
        self::assertSame('first', $reader->currentName());
        self::assertSame('first', $reader->currentName());
        self::assertSame(1, $log->summary()['puts']);
        $tx->commit();
        self::assertSame('second', $reader->currentName());
        self::assertSame('second', $reader->currentName());
        self::assertSame(['select', 'select', 'select', 'select'], $reads);
        self::assertSame(2, $log->summary()['puts']);
    }

    /** @dataProvider sharedBackends */
    public function testAnEarlierCommitHookCanStartANewWriteOnTheSameConnection(string $backend, string $factory): void
    {
        [$online, $offline] = $this->queryFactories($backend, $factory);
        $reads = $writes = [];
        $dsn = 'sqlite:' . $this->revisions . '/people.db';
        [$clients, $db] = $this->queryClients($writes, $dsn);
        [$peers] = $this->queryClients($reads, $dsn, seed: false);
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($peers, new SessionContext(), $online);
        $writer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $offline);
        self::assertSame('first', $reader->currentName());
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $tx->addAfterCommitCallback(static function () use ($writer, $tx): void {
            $tx->beginTransaction();
            $writer->renameMany([['name' => 'third']]);
        }, synchronize: true);
        $writer->rename();
        $tx->commit();
        self::assertSame('second', $reader->currentName());
        $tx->commit();
        self::assertSame('third', $reader->currentName());
        self::assertSame('third', $reader->currentName());
        self::assertSame(['select', 'select', 'select'], $reads);
    }

    /** @dataProvider sharedBackends */
    public function testOfflineBulkFailureInvalidatesRowsCommittedByAnEarlierItem(string $backend, string $factory): void
    {
        [$online, $offline] = $this->queryFactories($backend, $factory);
        $operations = [];
        [$clients] = $this->queryClients($operations);
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $online);
        $writer = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $offline);
        self::assertSame('first', $reader->currentName());
        $writer->renameMany([]);
        self::assertSame('first', $reader->currentName());
        try {
            $writer->renameMany([['name' => 'second'], ['name' => null]]);
            self::fail('Expected the second item to violate NOT NULL');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame('second', $reader->currentName());
        self::assertSame('second', $reader->currentName());
        self::assertSame(['select', 'update', 'update', 'select'], $operations);
    }

    /** @dataProvider sharedBackends */
    public function testWriterExitingBetweenCommitAndInvalidationCannotLeaveStaleRows(string $backend, string $factory): void
    {
        $namespace = $this->namespace('worker');
        $online = $this->connectedFactory($backend, $factory, $namespace);
        $operations = [];
        $dsn = 'sqlite:' . $this->revisions . '/people.db';
        [$clients] = $this->queryClients($operations, $dsn);
        $reader = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $online);
        self::assertSame('first', $reader->currentName());
        self::assertSame('first', $reader->currentName());

        // The child has its own connection and no access to the cache server.
        // Exit from an earlier synchronization hook, after PDO has committed.
        $worker = <<<'PHP'
            require $argv[1];
            $clients = new \Archetype\Database\ClientRegistry();
            $db = new \Archetype\Database\PdoClient(new \Test\Support\SqliteAccess([], $argv[2]));
            $clients->register('default', static fn() => $db);
            $offline = new $argv[4](
                new $argv[3](), new \Archetype\Cache\RegionsConfiguration(), $argv[5], queryRevisionDirectory: $argv[6],
            );
            $writer = \Test\Integration\BackendLifecycle\BackendLifecycleRegistry::create(
                $clients, new \Archetype\Mapper\SessionContext(), $offline,
            );
            $tx = $db->getTransactionManager();
            $tx->beginTransaction();
            $tx->addAfterCommitCallback(static fn() => exit(23), synchronize: true);
            $writer->rename();
            $tx->commit();
            PHP;
        $process = proc_open(
            [PHP_BINARY, '-r', $worker, dirname(__DIR__, 2) . '/vendor/autoload.php', $dsn, $backend, $factory, $namespace, $this->revisions],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(23, proc_close($process), $output);
        $operations = [];
        self::assertSame('second', $reader->currentName());
        self::assertSame('second', $reader->currentName());
        self::assertSame(['select'], $operations);
    }

    public function testLostRedisVersionCannotReviveAnEvictedEntry(): void
    {
        $backend = $this->connectRedis();
        $namespace = $this->namespace('redis-version');
        $factory = new RedisL2CacheFactory($backend, new RegionsConfiguration(), $namespace);
        $this->assertNoResurrection($factory, $namespace, $backend->del(...));
    }

    public function testRedisReadsExistingEntriesAndWritesTheSameBytes(): void
    {
        $backend = $this->connectRedis();
        $namespace = $this->namespace('redis-format');
        $factory = new RedisL2CacheFactory($backend, new RegionsConfiguration(), $namespace);
        $this->assertEntryFormat($factory, $backend, $namespace);
    }

    public function testMemcachedReadsExistingEntriesAndWritesTheSameBytes(): void
    {
        $backend = $this->connectMemcached();
        $namespace = $this->namespace('memcached-format');
        $factory = new MemcachedL2CacheFactory($backend, new RegionsConfiguration(), $namespace);
        $this->assertEntryFormat($factory, $backend, $namespace);
    }

    private function assertEntryFormat(L2CacheFactory $factory, \Redis|MemcachedMetaClient $backend, string $namespace): void
    {
        $space = new RegionKeySpace('query', 'entries', $namespace);
        $region = $factory->getQueryRegion('entries');
        self::assertNull($region->get('item'));
        $key = $space->entryKey($backend->get($space->versionKey()), 'item');
        try {
            foreach ([false, 0, '0', null, [], ['rows' => [['n' => 0, 'enabled' => false, 'field' => null]]]] as $value) {
                $bytes = serialize(['v' => $value]);
                $backend->set($key, $bytes);
                self::assertSame($value, $region->get('item'));
                $region->evict('item');
                self::assertSame($backend instanceof \Redis ? false : null, $backend->get($key));
                $region->put('item', $value, 30);
                self::assertSame($bytes, $backend->get($key));
            }
            foreach (['', 'damaged', 'b:0;', 'a:1:{s:1:"v";', serialize(['missing' => 1])] as $bad) {
                $backend->set($key, $bad);
                self::assertNull($region->get('item'));
            }
            $backend->set($key, serialize(['v' => new \stdClass()]));
            self::assertNotInstanceOf(\stdClass::class, $region->get('item'));
            $region->put('item', 'recovered', 30);
            self::assertSame('recovered', $region->get('item'));
        } finally {
            $region->evict('item');
            if ($backend instanceof \Redis) {
                $backend->del($space->versionKey());
            } else {
                $backend->delete($space->versionKey());
            }
        }
    }

    public function testLostMemcachedVersionCannotReviveAnEvictedEntry(): void
    {
        $backend = $this->connectMemcached();
        $namespace = $this->namespace('memcached-version');
        $factory = new MemcachedL2CacheFactory($backend, new RegionsConfiguration(), $namespace);
        $this->assertNoResurrection($factory, $namespace, $backend->delete(...));
    }

    private function assertNoResurrection(L2CacheFactory $factory, string $namespace, callable $drop): void
    {
        $version = (new RegionKeySpace('query', 'history', $namespace))->versionKey();
        $region = $factory->getQueryRegion('history');
        try {
            $region->put('id', 'obsolete', 30);
            self::assertSame('obsolete', $region->get('id'));
            $region->evictAll();
            self::assertNull($region->get('id'));
            self::assertTrue((bool) $drop($version));
            self::assertNull($region->get('id'));

            $region->put('id', 'another revision', 30);
            self::assertTrue((bool) $drop($version));
            $region->evictAll();
            self::assertNull($region->get('id'));
        } finally {
            $drop($version);
        }
    }

    public function testLongMemcachedLifetimeIsRelativeForEntriesAndLocks(): void
    {
        $backend = $this->connectMemcached();
        $namespace = $this->namespace('memcached-long-ttl');
        $factory = new MemcachedL2CacheFactory(
            $backend, new RegionsConfiguration(), $namespace, lockLifetime: 31 * 86400, lockWaitTimeoutMs: 0,
        );
        $region = $factory->getEntityRegion('long');
        $space = new RegionKeySpace('entity', 'long', $namespace);
        try {
            foreach ([30 * 86400, 30 * 86400 + 1, 365 * 86400] as $ttl) {
                $region->put('item', $ttl, $ttl);
                self::assertSame($ttl, $region->get('item'));
            }
            $lock = $region->lock('item');
            try {
                [$version] = explode(':', $lock->getValue());
                self::assertSame($lock->getValue(), $backend->get($space->lockKey($version, 'item')));
            } finally {
                $region->unlock('item', $lock);
            }
        } finally {
            $region->evict('item');
            $backend->delete($space->versionKey());
        }
    }

    private function assertCanonicalBackendSemantics(L2CacheFactory $factory): void
    {
        $this->assertSame(45, $factory->getRegionsConfiguration()->getDefaultLifetime());

        $entity = $factory->getEntityRegion('shared');
        $this->assertSame($entity, $factory->getEntityRegion('shared'));
        $this->assertInstanceOf(ConcurrentRegion::class, $entity);

        $collection = $factory->getCollectionRegion('shared');
        $this->assertSame($collection, $factory->getCollectionRegion('shared'));
        $this->assertInstanceOf(ConcurrentRegion::class, $collection);

        $query = $factory->getQueryRegion('shared');
        $this->assertSame($query, $factory->getQueryRegion('shared'));

        $revisions = $factory->getQueryRevisions();
        $this->assertSame($revisions, $factory->getQueryRevisions());

        $entityValue = ['kind' => 'entity', 'id' => 1];
        $collectionValue = ['kind' => 'collection', 'ids' => [10, 11]];
        $queryValue = ['kind' => 'query', 'sql' => 'select 1'];

        $entity->put('same-key', $entityValue, 30);
        $collection->put('same-key', $collectionValue, 30);
        $query->put('same-key', $queryValue, 30);
        $revisions->beginInvalidation('posts')(true);

        $this->assertSame($entityValue, $entity->get('same-key'));
        $this->assertSame($collectionValue, $collection->get('same-key'));
        $this->assertSame($queryValue, $query->get('same-key'));
        $this->assertIsString($revisions->current('posts'));
        self::assertSame($revisions->current('posts'), $revisions->current(' posts '));
        $stamps = [];
        for ($i = 0; $i < 5; $i++) {
            $revisions->beginInvalidation('posts')(true);
            $stamps[] = $revisions->current('posts');
        }
        $this->assertCount(5, array_unique($stamps));

        $entity->evictAll();

        $this->assertNull($entity->get('same-key'));
        $this->assertSame($collectionValue, $collection->get('same-key'));
        $this->assertSame($queryValue, $query->get('same-key'));
        $this->assertIsString($revisions->current('posts'));

        $query->evictAll();

        $this->assertNull($query->get('same-key'));
        $this->assertSame($collectionValue, $collection->get('same-key'));
        $this->assertIsString($revisions->current('posts'));

        $collection->evict('same-key');
        $this->assertNull($collection->get('same-key'));

        $this->assertLocking($entity);
        $this->assertLocking($collection);
        $this->assertRecovery($entity);
        $this->assertQueryCountsAfterFailure($factory);

        foreach ([false, 0, '0', null, ['id' => 0, 'active' => false, 'info' => null]] as $value) {
            $query->put('value', $value, 30);
            self::assertSame($value, $query->get('value'));
            $query->evict('value');
            self::assertNull($query->get('value'));
        }
    }

    private function connectedFactory(string $backend, string $factory, string $namespace): L2CacheFactory
    {
        $client = $backend === \Redis::class ? $this->connectRedis() : $this->connectMemcached();
        return new $factory($client, new RegionsConfiguration(), $namespace, queryRevisionDirectory: $this->revisions);
    }

    /** @return array{L2CacheFactory, L2CacheFactory} Connected reader and disconnected writer. */
    private function queryFactories(string $backend, string $factory): array
    {
        $namespace = $this->namespace('query');
        return [
            $this->connectedFactory($backend, $factory, $namespace),
            new $factory(new $backend(), new RegionsConfiguration(), $namespace, queryRevisionDirectory: $this->revisions),
        ];
    }

    private function seedPeople(PdoClient $db): void
    {
        $db->update('CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $db->insert("INSERT INTO people VALUES (1, 'first')");
    }

    /** @return array{ClientRegistry,PdoClient} */
    private function queryClients(array &$operations, ?string $dsn = null, bool $seed = true): array
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\BackendLifecycle">
                <select id="currentName" resultType="string" cacheRegion="0" cacheTtl="30">
                    SELECT name FROM people WHERE id = 1
                </select>
                <update id="rename">UPDATE people SET name = 'second' WHERE id = 1</update>
                <update id="renameMany" bulkParam="people">UPDATE people SET name = #{people.name} WHERE id = 1</update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $operations = [];
        $db = new PdoClient(new SqliteAccess([], $dsn), static function (string $kind) use (&$operations): void {
            $operations[] = $kind;
        });
        if ($seed) {
            $this->seedPeople($db);
            $operations = [];
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return [$clients, $db];
    }

    private function assertQueryCountsAfterFailure(L2CacheFactory $factory): void
    {
        $operations = [];
        [$clients, $db] = $this->queryClients($operations, seed: false);
        $log = new StatisticsCacheLogger();
        $mapper = BackendLifecycle\BackendLifecycleRegistry::create($clients, new SessionContext(), $factory, $log);
        try {
            $mapper->currentName();
            self::fail('The missing table should fail the first read');
        } catch (\PDOException $error) {
            self::assertStringContainsString('people', $error->getMessage());
        }
        self::assertSame(0, $log->summary()['puts']);
        $this->seedPeople($db);
        $operations = [];
        self::assertSame('first', $mapper->currentName());
        self::assertSame('first', $mapper->currentName());
        $mapper->rename();
        self::assertSame('second', $mapper->currentName());
        self::assertSame('second', $mapper->currentName());
        self::assertSame(['select', 'update', 'select'], $operations);
        self::assertSame([
            'hits' => 2, 'misses' => 3, 'puts' => 2, 'evictions' => 0, 'regionEvictions' => 1,
        ], $log->regionSummary('0'));
    }

    private function assertRecovery(ConcurrentRegion $region): void
    {
        $logger = new StatisticsCacheLogger();
        $cache = new RegionPersister($region, 'read_write', $logger);
        self::assertNull($cache->load('item'));
        $cache->store('item', ['id' => 0], 30);
        $owner = $region->lock('item');
        try {
            $region->unlock('item', new Lock('invalid'));
            $region->unlock('item', new Lock(':empty'));
            $cache->store('item', ['id' => 1], 30);
            self::fail('A competing writer should time out');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Failed to acquire cache lock', $error->getMessage());
        } finally {
            $region->unlock('item', $owner);
        }
        self::assertSame(['id' => 0], $cache->load('item'));
        $cache->store('item', ['id' => 2], 30);
        self::assertSame(['id' => 2], $cache->load('item'));
        $cache->store('item', ['unsupported' => new \stdClass()], 30);
        self::assertNull($cache->load('item'));
        $cache->store('item', ['id' => 3], 30);
        $cache->evictRegion();
        self::assertNull($cache->load('item'));
        self::assertSame([
            'hits' => 2, 'misses' => 3, 'puts' => 3, 'evictions' => 1, 'regionEvictions' => 1,
        ], $logger->summary());
        self::assertSame($logger->summary(), $logger->regionSummary($region->getName()));
    }

    private function assertLocking(ConcurrentRegion $region): void
    {
        $previous = $region->lock('lock-key');
        $region->evictAll();
        $lock = $region->lock('lock-key');

        try {
            // Releasing the old generation must leave the new owner's lock intact.
            $region->unlock('lock-key', $previous);
            $region->lock('lock-key');
            $this->fail('Expected second lock acquisition to time out.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to acquire cache lock', $e->getMessage());
        } finally {
            $region->unlock('lock-key', $lock);
        }

        $reacquired = $region->lock('lock-key');
        $region->unlock('lock-key', $reacquired);
    }

    private function connectRedis(?\Redis $redis = null): \Redis
    {
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('ext-redis is not available.');
        }

        $redis ??= new \Redis();
        $host = (string)(getenv('ARCHETYPE_TEST_REDIS_HOST') ?: 'redis');
        $port = (int)(getenv('ARCHETYPE_TEST_REDIS_PORT') ?: 6379);
        $password = getenv('ARCHETYPE_TEST_REDIS_PASS');
        if ($password === false || $password === '') {
            $password = (string)(getenv('REDIS_PASSWORD') ?: 'secret_redis');
        }

        try {
            if ($redis->connect($host, $port, 1.0) !== true) {
                $this->markTestSkipped("Redis backend is not reachable at {$host}:{$port}.");
            }
            if ($password !== '') {
                $redis->auth($password);
            }
            $redis->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis backend is not available: ' . $e->getMessage());
        }

        return $redis;
    }

    private function connectMemcached(?MemcachedMetaClient $memcached = null): MemcachedMetaClient
    {
        $memcached ??= new MemcachedMetaClient();
        $host = (string)(getenv('ARCHETYPE_TEST_MEMCACHED_HOST') ?: 'memcached');
        $port = (int)(getenv('ARCHETYPE_TEST_MEMCACHED_PORT') ?: 11211);
        $memcached->addServer($host, $port);
        $key = $this->namespace('memcached-probe');
        try {
            $memcached->set($key, 'ok', 5);
        } catch (\RuntimeException $e) {
            if (getenv('ARCHETYPE_TEST_MEMCACHED_HOST') !== false) {
                throw $e;
            }
            $this->markTestSkipped('Memcached backend is not available: ' . $e->getMessage());
        }
        self::assertSame('ok', $memcached->get($key));
        $memcached->delete($key);
        return $memcached;
    }

    private function namespace(string $backend): string
    {
        return 'archetype:test:l2:' . $backend . ':' . bin2hex(random_bytes(6));
    }
}
