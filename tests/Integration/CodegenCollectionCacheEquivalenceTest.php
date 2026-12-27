<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\CollectionOwners;
use Test\Support\SqliteAccess;

/** @group security */
final class CodegenCollectionCacheEquivalenceTest extends TestCase
{
    private PdoClient $db;
    private array $calls = [];

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]), function (string $kind, string $sql, ?array $args): void {
            if ($kind === 'select') {
                $this->calls[] = [$sql, array_values($args ?? [])];
            }
        });
    }

    public static function zeros(): iterable
    {
        foreach ([false, true] as $reverse) {
            foreach ([-1, 3] as $precision) {
                foreach (['WideBatch', 'RatedBatch', 'Direct', 'Lazy', 'Rated', 'RatedLazy'] as $mode) {
                    yield [$mode, $reverse, $precision];
                }
            }
        }
    }

    /** @dataProvider zeros */
    public function testSignedZeroRetainsEveryMatch(string $mode, bool $reverse, int $precision): void
    {
        $pair = str_starts_with($mode, 'Rated');
        $key = $pair ? "'APR' AS code, CAST(raw AS REAL) AS rate" : 'CAST(raw AS REAL) AS owner_key';
        $this->db->update('CREATE TABLE source (seq INTEGER PRIMARY KEY, id INTEGER, raw TEXT)');
        $this->db->insert("INSERT INTO source VALUES (?,10,'0.0'), (?,20,'-0.0')", $reverse ? [2, 1] : [1, 2]);
        $this->db->update("CREATE VIEW owners AS SELECT seq, $key FROM source");
        $this->db->update("CREATE VIEW members AS SELECT id, $key FROM source");
        $col = $pair ? 'rate' : 'owner_key';
        $actual = $this->db->select("SELECT $col FROM members ORDER BY id");
        self::assertSame(['0000000000000000', '8000000000000000'], array_map(
            static fn(array $row) => bin2hex(pack('E', $row[$col])), $actual,
        ));
        $keys = $pair ? [['code' => 'APR', 'rate' => 0.0], ['rate' => -0.0, 'code' => 'APR']]
            : [['owner' => 0.0], ['owner' => -0.0]];
        $ids = $pair ? [10, 20] : [20, 10];
        $before = ini_set('serialize_precision', (string)$precision);
        try {
            $this->verify($mode, [$ids, $ids], $keys);
        } finally {
            ini_set('serialize_precision', $before);
        }
    }

    public static function widening(): iterable
    {
        foreach (['ANY', 'INTEGER', 'REAL'] as $storage) {
            foreach (['Rated', 'RatedLazy', 'RatedBatch', 'RawRate', 'RawRateBatch'] as $mode) {
                yield "$mode $storage" => [$mode, $storage];
            }
        }
    }

    /** @dataProvider widening */
    public function testFloatArgumentBeforeLookupAndBinding(string $mode, string $storage): void
    {
        $this->db->update("CREATE TABLE owners(seq INTEGER PRIMARY KEY, code TEXT, rate $storage) STRICT");
        $this->db->update("CREATE TABLE members(id INTEGER PRIMARY KEY, code TEXT, rate $storage) STRICT");
        $this->db->insert("INSERT INTO owners VALUES (1,'APR',1)");
        $this->db->insert("INSERT INTO members VALUES (10,'APR',1)");
        $typed = !str_starts_with($mode, 'Raw');
        $rate = $typed || $storage === 'REAL' ? 1.0 : 1;
        $expected = $typed && $storage === 'ANY' ? [] : [10];
        $this->verify($mode, [$expected], [['rate' => $rate, 'code' => 'APR']], $rate);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $source = new CollectionOwners($this->db, $mode);
        $source->read($cache, 1, 1);
        $api = $source->session($cache);
        $integer = ['code' => 'APR', 'rate' => 1];
        self::assertSame($typed || $storage !== 'REAL', $api->containsCollection($source->relation, $integer));
        $api->evictCollection($source->relation, $integer);
        self::assertSame(!$typed && $storage === 'REAL', $api->containsCollection(
            $source->relation, ['code' => 'APR', 'rate' => 1.0],
        ));
    }

    public function testFloatCannotUseAStringAsAnAddressEvenWithAWarmEmptyList(): void
    {
        $this->db->update('CREATE TABLE owners(seq INTEGER PRIMARY KEY, code TEXT, rate ANY) STRICT');
        $this->db->update('CREATE TABLE members(id INTEGER PRIMARY KEY, code TEXT, rate ANY) STRICT');
        $this->db->insert("INSERT INTO owners VALUES (1,'APR',1), (2,'APR','1')");
        foreach (['Rated', 'RatedLazy', 'RatedBatch'] as $mode) {
            $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
            $source = new CollectionOwners($this->db, $mode);
            self::assertSame([[]], $source->read($cache, 1, 1));
            $api = $source->session($cache);
            self::assertTrue($api->containsCollection($source->relation, ['code' => 'APR', 'rate' => 1.0]));
            self::assertFalse($api->containsCollection($source->relation, ['code' => 'APR', 'rate' => '1']));
            $this->calls = [];
            try {
                $source->read($cache, 2, 2);
                self::fail('A numeric string is not accepted by a strict float parameter');
            } catch (\TypeError $error) {
                self::assertStringContainsString('float', $error->getMessage());
            }
            self::assertCount(1, $this->calls);
        }
    }

    public function testIntegerParameterDoesNotProveCoverageForAnAbsoluteValuePredicate(): void
    {
        $this->db->update('CREATE TABLE owners(seq INTEGER PRIMARY KEY, owner_key INTEGER)');
        $this->db->update('CREATE TABLE members(id INTEGER PRIMARY KEY, owner_key INTEGER)');
        $this->db->insert('INSERT INTO owners VALUES (1,1),(2,-1),(3,2)');
        $this->db->insert('INSERT INTO members VALUES (10,1),(20,-1)');
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $direct = new CollectionOwners($this->db, 'Magnitude');
        $batch = new CollectionOwners($this->db, 'MagnitudeBatch');
        $expected = [[20, 10], [20, 10], []];
        self::assertSame($expected, $batch->read(null, 1, 3));
        self::assertSame([[1, 3], [0, 1, 1, -1], [0, 2]], array_column($this->calls, 1));
        self::assertSame($expected, $direct->read($cache, 1, 3));
        // The writing connection deliberately bypasses L2 inside the transaction.
        $api = (new CollectionOwners(new PdoClient(new SqliteAccess([])), 'Magnitude'))->session($cache);
        $tx = $this->db->getTransactionManager();
        foreach ([false, true] as $commit) {
            $writer = $direct->session($cache);
            $item = $writer->member(10);
            $item->owner = 2;
            $tx->beginTransaction();
            $tx->beginTransaction();
            self::assertSame(1, $writer->move($item));
            self::assertTrue($tx->commit());
            foreach ([1, -1, 2] as $owner) {
                self::assertTrue($api->containsCollection($direct->relation, compact('owner')));
            }
            self::assertTrue($commit ? $tx->commit() : $tx->rollBack());
            foreach ([1, -1, 2] as $owner) {
                self::assertSame(!$commit, $api->containsCollection($direct->relation, compact('owner')));
            }
            $this->calls = [];
            self::assertSame($commit ? [[20], [20], [10]] : $expected, $direct->read($cache, 1, 3));
            self::assertCount($commit ? 4 : 1, $this->calls);
        }
    }

    public function testTextZerosHaveDifferentMembershipEvenAfterSwitchingLoaders(): void
    {
        $this->db->update('CREATE TABLE owners(seq INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->update('CREATE TABLE members(id INTEGER PRIMARY KEY, owner_key TEXT)');
        $this->db->insert("INSERT INTO owners VALUES (1,'0.0'), (2,'-0.0')");
        $this->db->insert("INSERT INTO members VALUES (10,'0.0'), (20,'-0.0')");
        $direct = new CollectionOwners($this->db);
        $batch = new CollectionOwners($this->db, 'WideBatch');
        foreach ([[$direct, $batch], [$batch, $direct]] as [$first, $second]) {
            $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
            foreach ([$first, $second, $second] as $pass => $reader) {
                $this->calls = [];
                self::assertSame([[10], [20]], $reader->read($cache, 1, 2));
                if ($pass === 2) {
                    self::assertCount(1, $this->calls);
                }
            }
        }
    }

    private function verify(string $mode, array $expected, array $keys, int|float|null $rate = null): void
    {
        $source = new CollectionOwners($this->db, $mode);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $api = $source->session($cache);
        foreach ([null, $cache, $cache, $cache, $cache] as $pass => $factory) {
            if ($pass === 3) {
                $api->evictCollection($source->relation, $keys[0]);
                self::assertFalse($api->containsCollection($source->relation, $keys[0]));
                if (isset($keys[1])) {
                    self::assertTrue($api->containsCollection($source->relation, $keys[1]));
                }
            }
            $this->calls = [];
            $ids = $source->read($factory, 1, count($expected));
            self::assertSame($expected, $ids, json_encode($this->calls, JSON_THROW_ON_ERROR));
            self::assertCount(match ($pass) {
                2, 4 => 1,
                3 => 2,
                default => str_ends_with($mode, 'Batch') ? 2 : count($expected) + 1,
            }, $this->calls);
            if ($rate !== null && isset($this->calls[1])) {
                $values = $this->calls[1][1];
                self::assertSame($rate, end($values));
            }
            if ($factory !== null) {
                foreach ($keys as $key) {
                    self::assertTrue($api->containsCollection($source->relation, $key));
                }
            }
        }
    }
}
