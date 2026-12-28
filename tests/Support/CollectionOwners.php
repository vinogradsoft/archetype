<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\Assert;

/** Owner identity (seq) is independent of the argument used to load members. */
final class CollectionOwners
{
    public const string RELATION = ListOwner::class . '::members';
    public const string REGION = 'owner.lists';

    private const string XML = <<<'XML'
        <mapper namespace="Test\Generated\OwnerLists" classPrefix="%s" interface="%s">
          <resultMap id="Owner" type="Test\Support\ListOwner">
            <id property="id" column="seq"/>
            <collection property="members" select="members" column="owner_key" %s
                        cacheUsage="read_write" cacheRegion="owner.lists"/>
          </resultMap>
          <resultMap id="Member" type="Test\Support\ListMember" update="move"
                     cacheUsage="read_write" cacheRegion="owner.members">
            <id property="id" column="id"/>
            <result property="owner" column="owner_key"/>
          </resultMap>
          <select id="owners" resultMap="Owner">
            SELECT seq, owner_key FROM owners WHERE seq BETWEEN #{first} AND #{last} ORDER BY seq
          </select>
          <select id="members" resultMap="Member">
            SELECT id, owner_key FROM members WHERE owner_key = #{owner} ORDER BY id DESC
          </select>
          <select id="batch" resultMap="Member">
            <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
              SELECT #{pos} AS list_pos, id, owner_key FROM members WHERE owner_key = #{key}
            </foreach>
            ORDER BY list_pos, id DESC
          </select>
          <select id="member" resultMap="Member" lookup="cache">
            SELECT id, owner_key FROM members WHERE id = #{id}
          </select>
          <update id="move">UPDATE members SET owner_key = #{item.owner} WHERE id = #{item.id}</update>
        </mapper>
        XML;

    private const string RATED_XML = <<<'XML'
        <mapper namespace="Test\Generated\OwnerLists" classPrefix="%s" interface="%s">
          <resultMap id="Owner" type="Test\Support\ListOwner">
            <id property="id" column="seq"/>
            <collection property="members" select="members" column="{rate=rate,code=code}" %s
                        cacheUsage="read_only" cacheRegion="rated.lists"/>
          </resultMap>
          <resultMap id="Member" type="Test\Support\RatedMember" cacheUsage="read_only" cacheRegion="rated.members">
            <id property="id" column="id"/>
            <result property="code" column="code"/>
            <result property="rate" column="rate"/>
          </resultMap>
          <select id="owners" resultMap="Owner">
            SELECT seq, code, rate FROM owners WHERE seq BETWEEN #{first} AND #{last} ORDER BY seq
          </select>
          <select id="members" resultMap="Member">
            SELECT id, code, rate FROM members WHERE code = #{code} AND rate = #{rate} ORDER BY id
          </select>
          <select id="batch" resultMap="Member">
            <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
              SELECT #{pos} AS list_pos, id, code, rate FROM members WHERE code = #{key.code} AND rate = #{key.rate}
            </foreach>
            ORDER BY list_pos, id
          </select>
        </mapper>
        XML;

    private readonly ClientRegistry $clients;
    public readonly string $relation;
    private readonly string $registry;

    public function __construct(Client $db, string $mode = 'Direct')
    {
        $this->clients = new ClientRegistry();
        $this->clients->register('default', static fn() => $db);
        $interface = match ($mode) {
            'Typed', 'TypedBatch', 'Exact', 'Magnitude', 'MagnitudeBatch' => IntegerOwnerLists::class,
            'StringDirect', 'StringBatch' => StringOwnerLists::class,
            'Rated', 'RatedLazy', 'RatedBatch' => RatedOwnerLists::class,
            'RawRate', 'RawRateBatch' => RawRateOwnerLists::class,
            'Bulk' => BulkOwnerLists::class,
            default => UntypedOwnerLists::class,
        };
        $options = match ($mode) {
            'Batch', 'TypedBatch', 'StringBatch', 'MagnitudeBatch' => 'batch="true" batchPositionColumn="list_pos" selectBatchId="batch" batchChunk="2"',
            'WideBatch', 'RatedBatch', 'RawRateBatch' => 'batch="true" batchPositionColumn="list_pos" selectBatchId="batch"',
            'Exact' => 'keyComparison="exactInteger"',
            'Lazy', 'RatedLazy' => 'lazy="true" collectionClass="ArrayObject"',
            default => '',
        };
        $pair = in_array($interface, [RatedOwnerLists::class, RawRateOwnerLists::class], true);
        $xml = sprintf($pair ? self::RATED_XML : self::XML, $mode, $interface, $options);
        if (str_ends_with($mode, 'Batch') && $db instanceof PdoClient
            && $db->providerCapabilities()->dialect === \Archetype\Sql\SqlDialect::MySql) {
            $xml = str_replace('classPrefix="', 'classPrefix="Mysql', $xml);
            // MySQL cannot reopen a temporary table in consecutive UNION branches.
            $predicate = $pair ? 'code = #{key.code} AND rate = #{key.rate}' : 'owner_key = #{key}';
            $sql = <<<XML
                SELECT p.list_pos, m.* FROM members m JOIN (
                  <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
                    SELECT #{pos} AS list_pos
                  </foreach>
                ) p ON
                <foreach collection="keys" item="key" index="pos" separator=" OR " empty="error">
                  (p.list_pos = #{pos} AND $predicate)
                </foreach>
                XML;
            $start = strpos($xml, '<foreach');
            $xml = substr_replace($xml, $sql . ' ', $start, strpos($xml, 'ORDER BY list_pos') - $start);
        }
        if ($mode === 'Magnitude' || $mode === 'MagnitudeBatch') {
            $xml = str_replace(
                ['owner_key = #{owner}', 'owner_key = #{key}'],
                ['ABS(owner_key) = ABS(#{owner})', 'ABS(owner_key) = ABS(#{key})'],
                $xml,
            );
        }
        // A lazy proxy is specific to its mapper and named after the property.
        if ($mode === 'RatedLazy') {
            $xml = str_replace('property="members"', 'property="rated"', $xml);
        }
        $this->relation = $mode === 'RatedLazy' ? ListOwner::class . '::rated' : self::RELATION;
        if ($mode === 'Bulk') {
            $xml = str_replace(
                ['<collection ', '</mapper>'],
                ['<collection resultMap="Member" ownership="owned" updateBatch="moveAll" updateBatchParam="items" ',
                    '<update id="moveAll" bulkParam="items">
                        UPDATE members SET owner_key = #{items.owner} WHERE id = #{items.id}
                    </update></mapper>'],
                $xml,
            );
        }
        $this->registry = self::generate($xml);
    }

    public static function generate(string $xml): string
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry;
    }

    public function session(?L2CacheFactory $cache, ?StatisticsCacheLogger $log = null): object
    {
        return ($this->registry)::create($this->clients, new SessionContext(), $cache, $log);
    }

    public static function seed(PdoClient $db, bool $floats = false): void
    {
        $type = $floats ? 'REAL' : '';
        $db->update("CREATE TABLE owners (seq INTEGER PRIMARY KEY, owner_key $type)");
        $db->update("CREATE TABLE members (id INTEGER PRIMARY KEY, owner_key $type)");
        [$a, $b] = $floats ? ['1.23451', '1.23452'] : ['1', "'1'"];
        $db->insert("INSERT INTO owners VALUES (1,$a), (2,$b), (3,0), (4,9), (5,$a)");
        $db->insert("INSERT INTO members VALUES (10,$a), (11,$a), (20,$b), (30,0)");
    }

    public function read(?L2CacheFactory $cache, int $first, int $last, ?StatisticsCacheLogger $log = null): array
    {
        $owners = $this->session($cache, $log)->owners($first, $last);
        $property = $this->relation === self::RELATION ? 'members' : 'rated';
        return array_map(static fn(ListOwner $owner) => array_column(
            is_array($owner->$property) ? $owner->$property : iterator_to_array($owner->$property), 'id',
        ), $owners);
    }

    /** The caller supplies empty tables with the desired SQL affinity and collation. */
    public static function checkBatchComparison(
        PdoClient $db,
        L2CacheFactory $reader,
        L2CacheFactory $peer,
        int|string $stored,
        string $alternate,
        bool $equivalent,
        string $mode = 'Batch',
        bool $reverse = false,
    ): void {
        $mysql = $db->providerCapabilities()->dialect === \Archetype\Sql\SqlDialect::MySql;
        $single = static fn($value) => $mysql ? [0, 0, $value] : [0, $value];
        $keys = $reverse ? [$alternate, $stored] : [$stored, $alternate];
        $both = $mysql ? [0, 1, 0, $keys[0], 1, $keys[1]] : [0, $keys[0], 1, $keys[1]];
        $third = is_int($stored) ? 4 : '4';
        $db->insert('INSERT INTO owners VALUES (1,?), (2,?), (3,?)', [...$keys, $third]);
        $db->insert('INSERT INTO members VALUES (10,?), (11,?), (30,?)', [$stored, $stored, $third]);
        $direct = new self($db);
        $batch = new self($db, $mode);
        $expected = $direct->read(null, 1, 3);
        $other = $equivalent ? [11, 10] : [];
        Assert::assertSame($reverse ? [$other, [11, 10], [30]] : [[11, 10], $other, [30]], $expected);
        $selects = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$selects): void {
            if ($kind === 'select' && str_contains($sql, 'FROM members')) {
                $selects[] = array_values($args ?? []);
            }
        });
        foreach ([null, $reader, $peer] as $pass => $cache) {
            $selects = [];
            Assert::assertSame($expected, $batch->read($cache, 1, 3));
            Assert::assertSame($pass === 2 ? [] : [$both, $single($third)], $selects);
        }

        $api = $batch->session($peer);
        foreach ($keys as $offset => $key) {
            $api->evictCollection(self::RELATION, ['owner' => $key]);
            Assert::assertFalse($api->containsCollection(self::RELATION, ['owner' => $key]));
            Assert::assertTrue($api->containsCollection(self::RELATION, ['owner' => $keys[1 - $offset]]));
            $selects = [];
            Assert::assertSame($expected, $batch->read($reader, 1, 3));
            Assert::assertSame([$single($key)], $selects);
            Assert::assertSame($expected, $batch->read($peer, 1, 3));
            Assert::assertSame([$single($key)], $selects);
        }

        // Refill both together and read the resulting entries through the single loader.
        foreach ($keys as $key) {
            $api->evictCollection(self::RELATION, ['owner' => $key]);
        }
        $selects = [];
        Assert::assertSame($expected, $batch->read($reader, 1, 3));
        Assert::assertSame([$both], $selects);
        Assert::assertSame($expected, $direct->read($peer, 1, 3));

        // Populate only one list first, then request the pair in a fresh session.
        foreach ($keys as $key) {
            $api->evictCollection(self::RELATION, ['owner' => $key]);
        }
        $selects = [];
        Assert::assertSame([$expected[0]], $batch->read($reader, 1, 1));
        Assert::assertSame(array_slice($expected, 0, 2), $batch->read($peer, 1, 2));
        Assert::assertSame([$single($keys[0]), $single($keys[1])], $selects);

        if (is_string($stored)) {
            // Both groups now have an exact PHP match. SQL decides if both also contain ID 20.
            $db->insert('INSERT INTO members VALUES (20,?)', [$alternate]);
            foreach ($keys as $key) {
                $api->evictCollection(self::RELATION, ['owner' => $key]);
            }
            $expected = $direct->read(null, 1, 2);
            $separate = $reverse ? [[20], [11, 10]] : [[11, 10], [20]];
            Assert::assertSame($equivalent ? [[20, 11, 10], [20, 11, 10]] : $separate, $expected);
            Assert::assertSame($expected, $batch->read(null, 1, 2));
            Assert::assertSame($expected, $batch->read($peer, 1, 2));
            $selects = [];
            Assert::assertSame($expected, $batch->read($reader, 1, 2));
            Assert::assertSame([], $selects);
        }
    }

    public static function checkRatedBatch(
        PdoClient $db,
        L2CacheFactory $reader,
        L2CacheFactory $peer,
        string $codeType,
        string $alternate,
        bool $equivalent,
        bool $reverse = false,
    ): void {
        [$first, $second] = $reverse ? [$alternate, 'APR'] : ['APR', $alternate];
        $db->update('CREATE TEMPORARY TABLE owners (seq INTEGER PRIMARY KEY, code VARCHAR(16), rate DOUBLE PRECISION)');
        $db->update("CREATE TEMPORARY TABLE members (id INTEGER PRIMARY KEY, code $codeType, rate DOUBLE PRECISION)");
        $db->insert('INSERT INTO owners VALUES (1,?,1.25), (2,?,1.25), (3,?,1.2501)', [$first, $second, $first]);
        $db->insert("INSERT INTO members VALUES (10,'APR',1.25), (20,?,1.25), (30,?,1.2501)", [$alternate, $first]);
        $direct = new self($db, 'Rated');
        $batch = new self($db, 'RatedBatch');
        $expected = $direct->read(null, 1, 3);
        $pair = $equivalent ? [[10, 20], [10, 20]] : ($reverse ? [[20], [10]] : [[10], [20]]);
        Assert::assertSame([...$pair, [30]], $expected);
        $selects = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$selects): void {
            if ($kind === 'select' && str_contains($sql, 'FROM members')) {
                $selects[] = array_values($args ?? []);
            }
        });
        $original = ini_set('serialize_precision', '3');
        try {
            $mysql = $db->providerCapabilities()->dialect === \Archetype\Sql\SqlDialect::MySql;
            $single = static fn($code, $rate) => $mysql ? [0, 0, $code, $rate] : [0, $code, $rate];
            $pairArgs = $mysql ? [0, 1, 0, $first, 1.25, 1, $second, 1.25] : [0, $first, 1.25, 1, $second, 1.25];
            $pairQueries = [$pairArgs];
            foreach ([null, $reader, $peer] as $pass => $cache) {
                $selects = [];
                Assert::assertSame($pair, $batch->read($cache, 1, 2));
                Assert::assertSame($pass === 2 ? [] : $pairQueries, $selects);
            }

            // SQL receives every original rate, including the one that rounds to 1.25.
            Assert::assertSame($expected, $batch->read(null, 1, 3));
            $pairQueries[0] = [...$pairQueries[0], 2, $first, 1.2501];
            if ($mysql) {
                array_splice($pairQueries[0], 2, 0, [2]);
            }
            Assert::assertSame($pairQueries, $selects);
            $selects = [];
            $api = $batch->session($peer);
            $near = ['rate' => 1.2501, 'code' => $first];
            Assert::assertFalse($api->containsCollection(self::RELATION, $near));
            Assert::assertSame($expected, $batch->read($peer, 1, 3));
            Assert::assertSame([$single($first, 1.2501)], $selects);
            ini_set('serialize_precision', '-1');
            $selects = [];
            $nearOwner = $batch->session($reader)->owners(3, 3)[0];
            Assert::assertSame(1.2501, $nearOwner->members[0]->rate);
            Assert::assertSame([], $selects);
            foreach ([[$second, $first], [$first, $second]] as [$evict, $keep]) {
                $key = ['rate' => 1.25, 'code' => $evict];
                $api->evictCollection(self::RELATION, $key);
                Assert::assertFalse($api->containsCollection(self::RELATION, $key));
                Assert::assertTrue($api->containsCollection(self::RELATION, ['code' => $keep, 'rate' => 1.25]));
                Assert::assertTrue($api->containsCollection(self::RELATION, $near));
                $selects = [];
                Assert::assertSame($expected, $batch->read($reader, 1, 3));
                Assert::assertSame([$single($evict, 1.25)], $selects);
                Assert::assertSame($expected, $batch->read($peer, 1, 3));
                Assert::assertSame([$single($evict, 1.25)], $selects);
            }
            Assert::assertSame($expected, $direct->read($peer, 1, 3));
        } finally {
            ini_set('serialize_precision', $original);
        }
    }

    public static function checkMove(L2CacheFactory $reader, L2CacheFactory $writer, bool $floatBatch = false): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        self::seed($db, $floatBatch);
        $lists = new self($db, $floatBatch ? 'Batch' : 'Direct');
        $log = new StatisticsCacheLogger();
        $selects = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$selects): void {
            if ($kind === 'select' && str_contains($sql, 'FROM members')) {
                $selects[] = array_values($args ?? []);
            }
        });
        $before = [[11, 10], [20]];
        $cold = $floatBatch ? [[0, 1.23451, 1, 1.23452]] : [[1], ['1']];
        $original = ini_set('serialize_precision', $floatBatch ? '3' : '-1');
        try {
            Assert::assertSame($before, $lists->read($reader, 1, 2));
            Assert::assertSame($cold, $selects);
            ini_set('serialize_precision', '-1');
            Assert::assertSame($before, $lists->read($writer, 1, 2));
            Assert::assertSame($cold, $selects);
        } finally {
            ini_set('serialize_precision', $original);
        }

        $tx = $db->getTransactionManager();
        foreach ([false, true] as $commit) {
            $session = $lists->session($writer, $log);
            $item = $session->member(10);
            $item->owner = $floatBatch ? 1.23452 : '1';
            $tx->beginTransaction();
            Assert::assertSame(1, $session->move($item));
            Assert::assertSame(0, $log->regionSummary(self::REGION)['regionEvictions']);
            Assert::assertTrue($commit ? $tx->commit() : $tx->rollBack());
            Assert::assertSame((int)$commit, $log->regionSummary(self::REGION)['regionEvictions']);
            $selects = [];
            $expected = $commit ? [[11], [20, 10]] : $before;
            Assert::assertSame($expected, $lists->read($reader, 1, 2));
            Assert::assertSame($commit ? $cold : [], $selects);
            $selects = [];
            Assert::assertSame($expected, $lists->read($writer, 1, 2));
            Assert::assertSame([], $selects);
        }
    }
}

interface RatedOwnerLists
{
    public function owners(int $first, int $last): array;
    public function members(string $code, float $rate): array;
    public function batch(array $keys): array;
}

interface RawRateOwnerLists
{
    public function owners(int $first, int $last): array;
    public function members(string $code, $rate): array;
    public function batch(array $keys): array;
}

final class RatedMember
{
    public int $id;
    public string $code;
    public float $rate;
}

interface OwnerLists
{
    public function owners(int $first, int $last): array;
    public function batch(array $keys): array;
    public function member(int $id): ?ListMember;
    public function move(ListMember $item): int;
}

interface UntypedOwnerLists extends OwnerLists
{
    public function members($owner): array;
}

interface BulkOwnerLists extends UntypedOwnerLists
{
    public function moveAll(array $items): int;
}

interface IntegerOwnerLists extends OwnerLists
{
    public function members(int $owner): array;
}

interface StringOwnerLists extends OwnerLists
{
    public function members(string $owner): array;
}

final class ListOwner
{
    public int $id;
    public array|\ArrayObject $members;
    public \ArrayObject $rated;
}

final class ListMember
{
    public int $id;
    public mixed $owner;
}
