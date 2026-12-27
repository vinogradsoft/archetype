<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\CollectionCacheKey;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\CollectionOwners;
use Test\Support\SqliteAccess;

/**
 * @group security
 * @requires extension pdo_sqlite
 */
final class CodegenCollectionCacheKeyTest extends TestCase
{
    private PdoClient $db;
    private ArrayL2CacheFactory $cache;
    private StatisticsCacheLogger $log;
    private array $selects = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->log = new StatisticsCacheLogger();
        $this->db = new PdoClient(new SqliteAccess([]), function (string $kind, string $sql, ?array $args): void {
            if ($kind === 'select') {
                $this->selects[] = array_values($args ?? []);
            }
        });
    }

    public static function orders(): iterable
    {
        foreach (['Direct', 'Lazy', 'Batch'] as $mode) {
            foreach (['integer and text' => [1, '1'], 'double' => [1.23451, 1.23452]] as $name => $values) {
                foreach ($name === 'double' ? [-1, 3] : [-1] as $precision) {
                    foreach ([[1, 2], [2, 1]] as $order) {
                        yield "$mode $name $precision from $order[0]" => [$mode, $values, $precision, $order];
                    }
                }
            }
        }
    }

    /** @dataProvider orders */
    public function testFreshSessionsMatchSqlInBothFillOrders(string $mode, array $keys, int $precision, array $order): void
    {
        $original = ini_set('serialize_precision', (string)$precision);
        try {
            CollectionOwners::seed($this->db, is_float($keys[0]));
            $lists = new CollectionOwners($this->db, $mode);
            $expected = [1 => [[11, 10]], 2 => [[20]]];
            foreach ([null, $this->cache, $this->cache] as $pass => $cache) {
                foreach ($order as $seq) {
                    $this->selects = [];
                    self::assertSame($expected[$seq], $lists->read($cache, $seq, $seq, $this->log));
                    $queries = [[$seq, $seq]];
                    if ($pass !== 2) {
                        $queries[] = $mode === 'Batch' ? [0, $keys[$seq - 1]] : [$keys[$seq - 1]];
                    }
                    self::assertSame($queries, $this->selects);
                }
            }
            self::assertSame(2, $this->log->regionSummary(CollectionOwners::REGION)['hits']);
            $api = $lists->session($this->cache);
            $api->evictCollection(CollectionOwners::RELATION, ['owner' => $keys[0]]);
            self::assertFalse($api->containsCollection(CollectionOwners::RELATION, ['owner' => $keys[0]]));
            self::assertTrue($api->containsCollection(CollectionOwners::RELATION, ['owner' => $keys[1]]));
        } finally {
            ini_set('serialize_precision', $original);
        }
    }

    public static function grouped(): iterable
    {
        yield 'direct' => ['Direct', [[1], ['1'], [0], [9]]];
        yield 'batch' => ['Batch', [[0, 1, 1, '1'], [0, 0, 1, 9]]];
    }

    /** @dataProvider grouped */
    public function testLocalGroupingHandlesRepeatedOwnersEmptyListsAndPartialHits(string $mode, array $queries): void
    {
        CollectionOwners::seed($this->db);
        $lists = new CollectionOwners($this->db, $mode);
        $expected = [[11, 10], [20], [30], [], [11, 10]];
        foreach ([null, $this->cache, $this->cache] as $pass => $cache) {
            $this->selects = [];
            self::assertSame($expected, $lists->read($cache, 1, 5));
            self::assertSame($pass === 2 ? [[1, 5]] : [[1, 5], ...$queries], $this->selects);
        }
        $api = $lists->session($this->cache);
        self::assertTrue($api->containsCollection(CollectionOwners::RELATION, ['owner' => 9]));
        $api->evictCollection(CollectionOwners::RELATION, ['owner' => '1']);
        $this->selects = [];
        self::assertSame($expected, $lists->read($this->cache, 1, 5));
        self::assertSame([[1, 5], $mode === 'Batch' ? [0, '1'] : ['1']], $this->selects);
    }

    public function testCompositeBatchKeepsOwnersThroughNestedHydrationAndPartialHits(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\ScopedLists" interface="Test\Integration\ScopedLists">
              <resultMap id="Owner" type="Test\Support\ListOwner">
                <id property="id" column="seq"/>
                <collection property="members" column="{tenant=tenant_id,owner=owner_key}" select="members"
                            batch="true" batchPositionColumn="list_pos" selectBatchId="batch" batchChunk="2"
                            cacheUsage="read_only" cacheRegion="scoped.lists"/>
              </resultMap>
              <resultMap id="Member" type="Test\Integration\ScopedMember" cacheUsage="read_only" cacheRegion="scoped.members">
                <id property="id" column="id"/>
                <result property="owner" column="owner_key"/>
                <result property="tenant" column="tenant_id"/>
                <collection property="notes" column="id" select="notes"/>
              </resultMap>
              <resultMap id="Note" type="Test\Support\ListMember"><id property="id" column="id"/></resultMap>
              <select id="owners" resultMap="Owner">SELECT seq, owner_key, tenant_id FROM owners ORDER BY seq</select>
              <select id="members" resultMap="Member">
                SELECT id, owner_key, tenant_id FROM members WHERE owner_key = #{owner} AND tenant_id = #{tenant} ORDER BY id
              </select>
              <select id="batch" resultMap="Member">
                <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
                  SELECT #{pos} AS list_pos, id, owner_key, tenant_id FROM members
                  WHERE owner_key = #{key.owner} AND tenant_id = #{key.tenant}
                </foreach>
                ORDER BY list_pos, id
              </select>
              <select id="notes" resultMap="Note">SELECT id FROM notes WHERE member_id = #{member}</select>
            </mapper>
            XML;
        $registry = CollectionOwners::generate($xml);
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $session = fn() => $registry::create($clients, new SessionContext(), $this->cache);
        $this->db->update('CREATE TABLE owners(seq INTEGER PRIMARY KEY, owner_key, tenant_id INTEGER)');
        $this->db->update('CREATE TABLE members(id INTEGER PRIMARY KEY, owner_key, tenant_id INTEGER)');
        $this->db->update('CREATE TABLE notes(id INTEGER PRIMARY KEY, member_id INTEGER)');
        $this->db->insert("INSERT INTO owners VALUES (1,1,2), (2,'1',2), (3,1,3), (4,'2',3)");
        $this->db->insert("INSERT INTO members VALUES (10,1,2), (20,'1',2), (30,1,3)");
        $this->db->insert('INSERT INTO notes VALUES (90,20)');
        $api = $session();
        $first = ['tenant' => '2', 'owner' => 1];
        $second = ['owner' => '1', 'tenant' => 2];
        foreach ([[[0, 1, 2, 1, '1', 2], [0, 1, 3, 1, '2', 3]], [], [[0, '1', 2]]] as $pass => $batches) {
            if ($pass === 2) {
                $api->evictCollection(CollectionOwners::RELATION, array_reverse($second));
                self::assertTrue($api->containsCollection(CollectionOwners::RELATION, $first));
                self::assertFalse($api->containsCollection(CollectionOwners::RELATION, $second));
            }
            $this->selects = [];
            $owners = $session()->owners();
            self::assertSame([[10], [20], [30], []], array_map(
                static fn($owner) => array_column($owner->members, 'id'), $owners,
            ));
            self::assertSame([90], array_column($owners[1]->members[0]->notes, 'id'));
            // One root SELECT, the missing batches and three nested note queries.
            self::assertCount(4 + count($batches), $this->selects);
            self::assertSame([[], ...$batches], array_slice($this->selects, 0, 1 + count($batches)));
            self::assertTrue($api->containsCollection(CollectionOwners::RELATION, $second));
        }
    }

    public function testOldCollectionEntryIsNeverConsumed(): void
    {
        CollectionOwners::seed($this->db);
        $lists = new CollectionOwners($this->db);
        $key = md5(CollectionOwners::RELATION . "\0" . serialize(['owner' => 1]));
        $region = $this->cache->getCollectionRegion(CollectionOwners::REGION);
        $current = CollectionCacheKey::encode(CollectionOwners::RELATION, ['owner' => 1]);
        $previous = 'c2:' . substr($current, 3);
        foreach ([$key, $previous] as $old) {
            $region->put($old, ['ids' => [], 'meta' => ['relation' => CollectionOwners::RELATION, 'key' => $old]], 60);
        }
        self::assertFalse($lists->session($this->cache)->containsCollection(CollectionOwners::RELATION, ['owner' => 1]));
        self::assertSame([[11, 10]], $lists->read($this->cache, 1, 1));
        self::assertSame([[1, 1], [1]], $this->selects);
        self::assertNotNull($region->get($key));
        self::assertNotNull($region->get($current));
        $lists->session($this->cache)->evictCollection(CollectionOwners::RELATION, ['owner' => 1]);
        self::assertNull($region->get($current));
        self::assertSame([], $region->get($previous)['ids']);
    }

    public function testBatchMatchesSqlRowsReturnedAsTextWithoutChangingTheRequestedKey(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key INTEGER)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->insert('INSERT INTO owners VALUES (1,1), (2,2), (3,3)');
        $this->db->insert('INSERT INTO members VALUES (10,1), (11,1), (20,2)');
        $expected = (new CollectionOwners($this->db))->read(null, 1, 3);
        self::assertSame([[11, 10], [20], []], $expected);
        $lists = new CollectionOwners($this->db, 'Batch');
        foreach ([null, $this->cache, $this->cache] as $pass => $cache) {
            $this->selects = [];
            self::assertSame($expected, $lists->read($cache, 1, 3));
            self::assertSame($pass === 2 ? [[1, 3]] : [[1, 3], [0, 1, 1, 2], [0, 3]], $this->selects);
        }
        $api = $lists->session($this->cache);
        self::assertTrue($api->containsCollection(CollectionOwners::RELATION, ['owner' => 1]));
        self::assertFalse($api->containsCollection(CollectionOwners::RELATION, ['owner' => '1']));
    }

    public static function coercions(): iterable
    {
        yield 'text' => ['TEXT', "'1'", '1'];
        yield 'real' => ['REAL', '1.0', 1.0];
        yield 'integer' => ['INTEGER', "'01'", '01'];
    }

    /** @dataProvider coercions */
    public function testBatchVerifiesAnAmbiguousMissingOwnerUsingSql(string $type, string $literal, string|float $second): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key)');
        $this->db->update("CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key $type)");
        $this->db->insert("INSERT INTO owners VALUES (1,1), (2,$literal), (3,4)");
        $this->db->insert("INSERT INTO members VALUES (10,'1'), (11,'1'), (30,4)");
        $expected = (new CollectionOwners($this->db))->read(null, 1, 3);
        self::assertSame([[11, 10], [11, 10], [30]], $expected);
        $lists = new CollectionOwners($this->db, 'Batch');
        $this->selects = [];
        self::assertSame($expected, $lists->read($this->cache, 1, 3));
        self::assertSame([[1, 3], [0, 1, 1, $second], [0, 4]], $this->selects);
        $this->selects = [];
        self::assertSame($expected, $lists->read($this->cache, 1, 3));
        self::assertSame([[1, 3]], $this->selects);
    }

    public static function batchComparisons(): iterable
    {
        foreach ([false, true] as $reverse) {
            $order = $reverse ? 'alternate first' : 'stored first';
            yield "integer $order" => ['INTEGER', 1, '01', true, 'Batch', $reverse];
            foreach (['Batch', 'StringBatch'] as $mode) {
                yield "$mode NOCASE $order" => ['TEXT COLLATE NOCASE', 'APR', 'apr', true, $mode, $reverse];
                yield "$mode BINARY $order" => ['TEXT COLLATE BINARY', 'APR', 'apr', false, $mode, $reverse];
            }
        }
    }

    /** @dataProvider batchComparisons */
    public function testBatchMatchesSingleSelectAcrossFillOrdersAndPartialHits(
        string $type,
        int|string $stored,
        string $alternate,
        bool $equivalent,
        string $mode,
        bool $reverse,
    ): void {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key)');
        $this->db->update("CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key $type)");
        CollectionOwners::checkBatchComparison(
            $this->db, $this->cache, $this->cache, $stored, $alternate, $equivalent, $mode, $reverse,
        );
    }

    public function testBatchVerifiesAllUnmatchedOwnersTogetherAndCachesRealEmpties(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->insert("INSERT INTO owners VALUES (1,'A'), (2,'B'), (3,'C'), (4,'D')");
        $this->db->insert("INSERT INTO members VALUES (10,'A'), (11,'A')");
        $batch = new CollectionOwners($this->db, 'WideBatch');
        $expected = [[11, 10], [], [], []];
        self::assertSame($expected, $batch->read($this->cache, 1, 4));
        self::assertSame([[1, 4], [0, 'A', 1, 'B', 2, 'C', 3, 'D']], $this->selects);
        $this->selects = [];
        self::assertSame($expected, $batch->read($this->cache, 1, 4));
        self::assertSame([[1, 4]], $this->selects);
    }

    public static function textGroups(): iterable
    {
        yield 'distinct' => [['А', 'Б', 'В', 'Г', 'Д', 'Е', 'Ж', 'З']];
        yield 'two overlapping pairs' => [['APR', 'MAY', 'apr', 'may']];
    }

    /** @dataProvider textGroups */
    public function testBatchChecksForOverlappingNonemptyGroups(array $keys): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key TEXT COLLATE NOCASE)');
        foreach ($keys as $index => $key) {
            $this->db->insert('INSERT INTO owners VALUES (?,?)', [$index + 1, $key]);
            $this->db->insert('INSERT INTO members VALUES (?,?)', [$index + 10, $key]);
        }
        $bindings = [];
        foreach ($keys as $pos => $key) {
            array_push($bindings, $pos, $key);
        }
        $last = count($keys);
        $expected = (new CollectionOwners($this->db))->read(null, 1, $last);
        $batch = new CollectionOwners($this->db, 'WideBatch');
        foreach ([null, $this->cache, $this->cache] as $pass => $cache) {
            $this->selects = [];
            self::assertSame($expected, $batch->read($cache, 1, $last));
            self::assertSame($pass === 2 ? [[1, $last]] : [[1, $last], $bindings], $this->selects);
        }
    }

    public static function ratedCodes(): iterable
    {
        foreach ([false, true] as $reverse) {
            $order = $reverse ? 'alternate first' : 'stored first';
            yield "NOCASE $order" => ['NOCASE', 'apr', true, $reverse];
            yield "RTRIM $order" => ['RTRIM', 'APR ', true, $reverse];
            yield "BINARY $order" => ['BINARY', 'apr', false, $reverse];
        }
    }

    /** @dataProvider ratedCodes */
    public function testCompositeFloatBatchChecksBothNonemptyGroups(
        string $collation,
        string $alternate,
        bool $equivalent,
        bool $reverse,
    ): void {
        CollectionOwners::checkRatedBatch(
            $this->db, $this->cache, $this->cache, "TEXT COLLATE $collation", $alternate, $equivalent, $reverse,
        );
    }

    public function testCompositeFloatBatchRechecksOverlappingPairsAlongsideCacheHits(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, code TEXT, rate REAL)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, code TEXT COLLATE NOCASE, rate REAL)');
        $this->db->insert("INSERT INTO owners VALUES (1,'APR',1.25), (2,'APR',1.2501), (3,'apr',1.25), (4,'apr',1.2501)");
        $this->db->insert('INSERT INTO members SELECT seq * 10, code, rate FROM owners');
        $expected = (new CollectionOwners($this->db, 'Rated'))->read(null, 1, 4);
        self::assertSame([[10, 30], [20, 40], [10, 30], [20, 40]], $expected);
        $batch = new CollectionOwners($this->db, 'RatedBatch');
        $this->selects = [];
        self::assertSame($expected, $batch->read($this->cache, 1, 4));
        self::assertSame([[1, 4], [0, 'APR', 1.25, 1, 'APR', 1.2501, 2, 'apr', 1.25, 3, 'apr', 1.2501]], $this->selects);

        $api = $batch->session($this->cache);
        foreach (['APR', 'apr'] as $code) {
            $api->evictCollection(CollectionOwners::RELATION, ['code' => $code, 'rate' => 1.25]);
        }
        $this->selects = [];
        self::assertSame($expected, $batch->read($this->cache, 1, 4));
        self::assertSame([[1, 4], [0, 'APR', 1.25, 1, 'apr', 1.25]], $this->selects);
        $this->selects = [];
        self::assertSame($expected, $batch->read($this->cache, 1, 4));
        self::assertSame([[1, 4]], $this->selects);
    }

    public function testFailedSecondChunkDoesNotPublishAnyList(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key INTEGER)');
        $this->db->insert("INSERT INTO owners VALUES (1,1), (2,'01'), (3,3)");
        $this->db->insert('INSERT INTO members VALUES (10,1), (11,1)');
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
        $error = new \RuntimeException('second chunk failed');
        $client->method('select')->willReturnCallback(function (string $sql, array $args) use ($error): array {
            if (array_values($args) === [0, 3]) {
                throw $error;
            }
            return $this->db->select($sql, $args);
        });
        $lists = new CollectionOwners($client, 'Batch');
        try {
            $lists->read($this->cache, 1, 3);
            self::fail('Expected the second query to fail.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
        $api = $lists->session($this->cache);
        self::assertFalse($api->containsCollection(CollectionOwners::RELATION, ['owner' => 1]));
        self::assertFalse($api->containsCollection(CollectionOwners::RELATION, ['owner' => '01']));
        self::assertSame([[11, 10], [11, 10]], (new CollectionOwners($this->db))->read($this->cache, 1, 2));
    }

    public function testMixedFloatAndIntegerBindingsDoNotSplitTheSqlResultByReturnedType(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key)');
        $this->db->insert("INSERT INTO owners VALUES (1,1), (2,1.0), (3,'1')");
        $this->db->insert("INSERT INTO members VALUES (10,1), (11,1.0), (20,'1')");
        $expected = (new CollectionOwners($this->db))->read(null, 1, 3);
        // PDO binds 1.0 as text. SQLite matches both numeric rows to the integer argument.
        self::assertSame([[11, 10], [20], [20]], $expected);
        $batch = new CollectionOwners($this->db, 'WideBatch');
        foreach ([null, $this->cache, $this->cache] as $pass => $cache) {
            $this->selects = [];
            self::assertSame($expected, $batch->read($cache, 1, 3));
            if ($pass === 2) {
                self::assertSame([[1, 3]], $this->selects);
            }
        }
    }

    public function testBatchPreservesThePdoTypeWhenBlobAndTextRowsLookTheSameInPhp(): void
    {
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key)');
        $this->db->insert("INSERT INTO members VALUES (10,'ab'), (20,X'6162')");
        $blob = ['ab', \PDO::PARAM_LOB];
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
        $client->method('select')->willReturnCallback(function (string $sql, array $args) use ($blob): array {
            return str_contains($sql, 'FROM owners')
                ? [['seq' => 1, 'owner_key' => $blob], ['seq' => 2, 'owner_key' => 'ab']]
                : $this->db->select($sql, $args);
        });
        $lists = new CollectionOwners($client, 'Batch');
        self::assertSame([[20], [10]], $lists->read($this->cache, 1, 2));
        self::assertSame([[0, $blob], [0, 'ab']], $this->selects);
        $this->selects = [];
        self::assertSame([[20], [10]], $lists->read($this->cache, 1, 2));
        self::assertSame([], $this->selects);
    }

    public function testMoveBetweenDistinctRepresentations(): void
    {
        CollectionOwners::checkMove($this->cache, $this->cache);
    }

    public function testFloatBatchMoveAfterChangingSerializationPrecision(): void
    {
        CollectionOwners::checkMove($this->cache, $this->cache, floatBatch: true);
    }

    public static function writes(): iterable
    {
        yield 'direct' => ['Direct'];
        yield 'graph' => ['Graph'];
        yield 'bulk' => ['Bulk'];
    }

    /** @dataProvider writes */
    public function testUntypedWritesIntoTextColumnsEvictTheRegionOnlyOnCommit(string $mode): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->insert("INSERT INTO owners VALUES (1,'1'), (2,'2'), (3,'3')");
        $this->db->insert("INSERT INTO members VALUES (10,'1'), (20,'2')");
        $lists = new CollectionOwners($this->db, $mode);
        $expected = [[10], [20], []];
        self::assertSame($expected, $lists->read($this->cache, 1, 3));
        $tx = $this->db->getTransactionManager();
        foreach ([false, true] as $commit) {
            $writer = $lists->session($this->cache, $this->log);
            $item = $writer->member(10);
            $item->owner = 2;
            $tx->beginTransaction();
            match ($mode) {
                'Direct' => $writer->move($item),
                'Graph' => $writer->updateGraph($item),
                'Bulk' => $writer->moveAll([$item]),
            };
            self::assertSame(0, $this->log->regionSummary(CollectionOwners::REGION)['regionEvictions']);
            self::assertTrue($commit ? $tx->commit() : $tx->rollBack());
            $this->selects = [];
            self::assertSame($commit ? [[], [20, 10], []] : $expected, $lists->read($this->cache, 1, 3));
            self::assertSame($commit ? [[1, 3], ['1'], ['2'], ['3']] : [[1, 3]], $this->selects);
            self::assertSame((int)$commit, $this->log->regionSummary(CollectionOwners::REGION)['regionEvictions']);
        }
    }

    public static function textLoaders(): iterable
    {
        yield 'direct' => ['StringDirect'];
        yield 'batch' => ['StringBatch'];
    }

    /** @dataProvider textLoaders */
    public function testMoveInvalidatesEmptyListsForEverySpellingOnlyOnCommit(string $mode): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key TEXT COLLATE NOCASE)');
        $this->db->insert("INSERT INTO owners VALUES (1,'APR'), (2,'apr'), (3,'MAY')");
        $this->db->insert("INSERT INTO members VALUES (30,'MAY')");
        $lists = new CollectionOwners($this->db, $mode);
        $before = [[], [], [30]];
        self::assertSame($before, $lists->read($this->cache, 1, 3));
        $tx = $this->db->getTransactionManager();
        foreach ([false, true] as $commit) {
            $writer = $lists->session($this->cache, $this->log);
            $item = $writer->member(30);
            $item->owner = 'APR';
            $tx->beginTransaction();
            self::assertSame(1, $writer->move($item));
            self::assertSame(0, $this->log->regionSummary(CollectionOwners::REGION)['regionEvictions']);
            self::assertTrue($commit ? $tx->commit() : $tx->rollBack());
            $expected = $commit ? [[30], [30], []] : $before;
            self::assertSame($expected, $lists->read($this->cache, 1, 3));
            self::assertSame((int)$commit, $this->log->regionSummary(CollectionOwners::REGION)['regionEvictions']);
            $this->selects = [];
            self::assertSame($expected, $lists->read($this->cache, 1, 3));
            self::assertSame([[1, 3]], $this->selects);
        }
    }

    public function testIntegerLoaderUsesItsDeclaredTypeForPdoTextAndPhpIntegers(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->insert("INSERT INTO owners VALUES (1,'1'), (2,'2'), (3,'3')");
        $this->db->insert("INSERT INTO members VALUES (10,'1'), (20,'2')");
        $lists = new CollectionOwners($this->db, 'Typed');
        self::assertSame([[10], [20], []], $lists->read($this->cache, 1, 3));
        self::assertSame([[1, 3], [1], [2], [3]], $this->selects);
        $writer = $lists->session($this->cache, $this->log);
        self::assertTrue($writer->containsCollection(CollectionOwners::RELATION, ['owner' => '1']));
        self::assertFalse($writer->containsCollection(CollectionOwners::RELATION, ['owner' => '01']));
        $item = $writer->member(10);
        self::assertSame('1', $item->owner);
        $item->owner = 2;
        self::assertSame(1, $writer->move($item));
        self::assertSame(1, $this->log->regionSummary(CollectionOwners::REGION)['regionEvictions']);
        $this->selects = [];
        self::assertSame([[], [20, 10], []], $lists->read($this->cache, 1, 3));
        self::assertSame([[1, 3], [1], [2], [3]], $this->selects);
    }

    public function testInexactIntegerWriteInvalidatesOnlyIfTheRowChanges(): void
    {
        $this->db->update('CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key INTEGER)');
        $this->db->update('CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key INTEGER)');
        $this->db->insert('INSERT INTO owners VALUES (1,1), (2,2), (3,3)');
        $this->db->insert('INSERT INTO members VALUES (10,1), (20,2)');
        $lists = new CollectionOwners($this->db, 'Exact');
        $before = [[10], [20], []];
        self::assertSame($before, $lists->read($this->cache, 1, 3));
        $this->db->update('CREATE TRIGGER skip BEFORE UPDATE ON members BEGIN SELECT RAISE(IGNORE); END');
        foreach ([0, 1] as $affected) {
            $writer = $lists->session($this->cache, $this->log);
            $item = $writer->member(10);
            // SQLite stores this input as 2. It cannot be used as an int loader key before SQL.
            $item->owner = '02';
            self::assertSame($affected, $writer->move($item));
            self::assertSame($affected, $this->log->regionSummary(CollectionOwners::REGION)['regionEvictions']);
            $this->selects = [];
            self::assertSame($affected ? [[], [20, 10], []] : $before, $lists->read($this->cache, 1, 3));
            self::assertSame($affected ? [[1, 3], [1], [2], [3]] : [[1, 3]], $this->selects);
            if ($affected === 0) {
                $this->db->update('DROP TRIGGER skip');
            }
        }
    }

    public static function loaders(): iterable
    {
        foreach (['Direct', 'Lazy', 'Batch'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** @dataProvider loaders */
    public function testDriverStringableIsOnlyConvertedByPdo(string $mode): void
    {
        CollectionOwners::seed($this->db);
        $key = new class implements \Stringable {
            public int $reads = 0;

            public function __serialize(): array
            {
                throw new \LogicException('Unexpected serialization');
            }

            public function __toString(): string
            {
                ++$this->reads;
                return '1';
            }
        };
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
        $client->method('select')->willReturnCallback(function (string $sql, array $args) use ($key, $mode): array {
            if (str_contains($sql, 'FROM owners')) {
                return [['seq' => 1, 'owner_key' => $key]];
            }
            self::assertSame($mode === 'Batch' ? [0, $key] : [$key], array_values($args));
            return $this->db->select($sql, $args);
        });
        $lists = new CollectionOwners($client, $mode);
        foreach ([1, 2] as $attempt) {
            self::assertSame([[20]], $lists->read($this->cache, 1, 1, $this->log));
            self::assertSame($attempt, $key->reads);
        }
        self::assertSame(StatisticsCacheLogger::EMPTY_COUNTS, $this->log->regionSummary(CollectionOwners::REGION));
    }

    /** @dataProvider loaders */
    public function testStreamBypassesBothCacheOperationsAndReachesPdoUnread(string $mode): void
    {
        CollectionOwners::seed($this->db);
        $this->db->insert("INSERT INTO members VALUES (40, X'6162')");
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, 'ab');
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
        $client->method('select')->willReturnCallback(function (string $sql, array $args) use ($stream): array {
            if (str_contains($sql, 'FROM owners') && $args['first'] === 1) {
                $owners = [['seq' => 1, 'owner_key' => $stream]];
                if ($args['last'] === 4) {
                    $owners[] = ['seq' => 2, 'owner_key' => '1'];
                    $owners[] = ['seq' => 3, 'owner_key' => 0];
                    $owners[] = ['seq' => 4, 'owner_key' => 1];
                }
                return $owners;
            }
            if (in_array($stream, $args, true)) {
                self::assertSame(0, ftell($stream));
            }
            return $this->db->select($sql, $args);
        });
        $lists = new CollectionOwners($client, $mode);
        self::assertSame([[30]], $lists->read($this->cache, 3, 3, $this->log));
        $initial = $this->log->regionSummary(CollectionOwners::REGION);
        try {
            foreach ([1, 2] as $_) {
                rewind($stream);
                self::assertSame([[40]], $lists->read($this->cache, 1, 1, $this->log));
                self::assertSame(2, ftell($stream));
            }
            $api = $lists->session($this->cache, $this->log);
            foreach ([$stream, new \stdClass(), static fn() => 1, [[['x']]]] as $value) {
                self::assertFalse($api->containsCollection(CollectionOwners::RELATION, ['owner' => $value]));
                $api->evictCollection(CollectionOwners::RELATION, ['owner' => $value]);
            }
            self::assertSame($initial, $this->log->regionSummary(CollectionOwners::REGION));
            self::assertTrue($api->containsCollection(CollectionOwners::RELATION, ['owner' => 0]));
            if ($mode === 'Batch') {
                foreach ([[[0, $stream], [0, '1', 1, 1]], [[0, $stream]]] as $queries) {
                    rewind($stream);
                    $this->selects = [];
                    self::assertSame([[40], [20], [30], [11, 10]], $lists->read($this->cache, 1, 4));
                    self::assertSame($queries, $this->selects);
                }
            }
        } finally {
            fclose($stream);
        }
    }

    /** @dataProvider loaders */
    public function testUnsupportedBindingsKeepThePdoError(string $mode): void
    {
        CollectionOwners::seed($this->db);
        $client = $this->createStub(Client::class);
        $client->method('getTransactionManager')->willReturn(new NoopTransactionExecutor('default'));
        $client->method('select')->willReturnCallback(function (string $sql, array $args) use (&$value): array {
            return str_contains($sql, 'FROM owners')
                ? [['seq' => 1, 'owner_key' => $value]]
                : $this->db->select($sql, $args);
        });
        $lists = new CollectionOwners($client, $mode);
        foreach ([new \stdClass(), static fn() => 1, [[['x']]]] as $value) {
            try {
                $lists->read($this->cache, 1, 1, $this->log);
                self::fail('Expected PDO binding to fail.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame(is_array($value) ? 'Expected a PDO binding pair [value, type].' : 'Invalid PDO parameter value.', $e->getMessage());
            }
        }
        self::assertSame(StatisticsCacheLogger::EMPTY_COUNTS, $this->log->regionSummary(CollectionOwners::REGION));
    }
}

interface ScopedLists
{
    public function owners(): array;
    public function members($owner, int $tenant): array;
    public function batch(array $keys): array;
    public function notes(int $member): array;
}

final class ScopedMember
{
    public int $id;
    public mixed $owner;
    public int $tenant;
    public array $notes;
}
