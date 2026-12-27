<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\BatchSelectPlan;
use Archetype\Codegen\Planning\DirectSelectPlan;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Integration\BatchRead\BatchReadMapper;
use Test\Integration\BatchRead\BatchReadRegistry;
use Test\Integration\BatchRead\RemoteBatchRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenBatchRelationReadTest extends TestCase
{
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;

    private const string XML = <<<'XML'
<mapper namespace="Test\Integration\BatchRead" interface="Test\Integration\BatchReadRepository">
  <resultMap id="Note" type="Test\Integration\BatchReadNote">
    <id property="id" column="id"/>
  </resultMap>
  <resultMap id="Child" type="Test\Integration\BatchReadChild" cacheUsage="nonstrict_read_write" cacheRegion="batch.children">
    <id property="id" column="id"/>
    <result property="owner" column="owner_id"/>
    <result property="slot" column="slot"/>
  </resultMap>
  <resultMap id="WithNotes" type="Test\Integration\BatchJoinedChild">
    <id property="id" column="id"/>
    <result property="owner" column="owner_id"/>
    <result property="slot" column="slot"/>
    <collection property="notes" resultMap="Note" columnPrefix="note_"/>
  </resultMap>
  <resultMap id="Parent" type="Test\Integration\BatchReadParent">
    <id property="id" column="seq"/>
    <collection property="children" column="{slot=slot,owner=owner_id}" select="forOwner" selectBatchId="forOwners"
                batch="true" batchPositionColumn="list_pos" batchParam="keys" batchChunk="2"/>
    <collection property="cached" column="{slot=slot,owner=owner_id}" select="forOwner" selectBatchId="forOwners"
                batch="true" batchPositionColumn="list_pos" batchParam="keys" batchChunk="2" cacheUsage="read_only" cacheRegion="batch.parents"/>
  </resultMap>
  <resultMap id="Joined" type="Test\Integration\BatchJoinedParent">
    <id property="id" column="seq"/>
    <collection property="children" column="owner_id" select="withNotes" batch="true" batchPositionColumn="list_pos" batchChunk="2"/>
  </resultMap>
  <resultMap id="Streamed" type="Test\Integration\BatchStreamedParent">
    <id property="id" column="seq"/>
    <collection property="children" column="owner_id" select="streamChildren" batch="true" keyComparison="exactInteger" batchChunk="2"/>
  </resultMap>
  <resultMap id="Single" type="Test\Integration\BatchSingleParent">
    <id property="id" column="seq"/>
    <collection property="children" column="{slot=slot,owner=owner_id}" select="forOwner"/>
  </resultMap>
  <resultMap id="Pair" type="Test\Integration\BatchReadPair">
    <id property="id" column="id"/>
    <association property="first" resultMap="Single" columnPrefix="a_"/>
    <association property="second" resultMap="Single" columnPrefix="b_"/>
  </resultMap>

  <select id="pair" resultMap="Pair">
    SELECT 1 AS id, 1 AS a_seq, 1 AS a_owner_id, '01' AS a_slot, 2 AS b_seq, 1 AS b_owner_id, '1' AS b_slot
  </select>
  <select id="parents" resultMap="Parent">
    SELECT seq, CAST(owner_id AS TEXT) AS owner_id, slot FROM parents ORDER BY seq
  </select>
  <select id="single" resultMap="Single">
    SELECT seq, CAST(owner_id AS TEXT) AS owner_id, slot FROM parents ORDER BY seq
  </select>
  <select id="joined" resultMap="Joined">SELECT seq, owner_id FROM parents ORDER BY seq</select>
  <select id="streamed" resultMap="Streamed">SELECT seq, owner_id FROM parents ORDER BY seq</select>
  <select id="forOwner" resultMap="Child">
    SELECT * FROM children WHERE owner_id = #{owner} AND slot = #{slot} ORDER BY id
  </select>
  <select id="forOwners" resultMap="Child">
    <foreach collection="keys" item="key" index="pos" separator=" UNION ALL " empty="error">
      SELECT #{pos} AS list_pos, * FROM children WHERE owner_id = #{key.owner} AND slot = #{key.slot}
    </foreach>
    ORDER BY list_pos, id
  </select>
  <select id="withNotes" resultMap="WithNotes">
    <foreach collection="ids" item="id" index="pos" separator=" UNION ALL " empty="error">
      SELECT #{pos} AS list_pos, c.*, n.id AS note_id FROM children c LEFT JOIN notes n ON n.child_id = c.id
      WHERE c.owner_id = #{id}
    </foreach>
    ORDER BY list_pos, id, note_id
  </select>
  <select id="streamChildren" resultMap="Child" stream="true">
    SELECT * FROM children WHERE owner_id IN
    <foreach collection="ids" item="id" open="(" close=")" separator=",">#{id}</foreach>
    ORDER BY id
  </select>
</mapper>
XML;

    public static function setUpBeforeClass(): void
    {
        $xml = self::XML;
        $remote = str_replace('<mapper ', '<mapper classPrefix="RemoteBatch" ', $xml);
        foreach (['single', 'parents', 'joined', 'streamed'] as $id) {
            $remote = str_replace("<select id=\"{$id}\"", "<select id=\"{$id}\" client=\"owners\"", $remote);
        }
        foreach ([$xml, $remote] as $mapping) {
            $mapping = (new MappingCompiler())->compileXml($mapping);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
        }
    }

    protected function setUp(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE parents (seq INTEGER PRIMARY KEY, owner_id INTEGER, slot TEXT)');
        $db->update('CREATE TABLE children (id INTEGER PRIMARY KEY, owner_id INTEGER, slot TEXT)');
        $db->update('CREATE TABLE notes (id INTEGER PRIMARY KEY, child_id INTEGER)');
        $db->insert("INSERT INTO parents VALUES (1,1,'01'),(2,1,'1'),(3,2,'1'),(4,1,'01'),(5,3,NULL),(6,NULL,'1')");
        $db->insert("INSERT INTO children VALUES (10,1,'01'),(11,1,'1'),(20,2,'1'),(30,3,'1')");
        $db->insert('INSERT INTO notes VALUES (100,10),(101,10),(200,20)');
        $this->clients = new ClientRegistry();
        $this->clients->register('default', static fn() => $db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
    }

    private function mapper(): BatchReadMapper
    {
        return BatchReadRegistry::create($this->clients, new SessionContext(), $this->cache);
    }

    public function testTwoJoinedPathsShareTheLoadAndBindTheirOwnColumns(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        [$first, $second] = $mapping->select('pair')->relations->selects;
        self::assertSame(['a_', 'b_'], [$first->prefix, $second->prefix]);
        self::assertNotSame($first->id, $second->id);
        self::assertInstanceOf(DirectSelectPlan::class, $first->load);
        self::assertSame($first->load, $second->load);
        self::assertSame($first->assignment, $second->assignment);
        self::assertSame($first->load, $mapping->select('single')->relations->selects[0]->load);
        self::assertSame(['owner' => 'owner_id', 'slot' => 'slot'], $first->load->columns);
        self::assertSame(['owner' => 'int', 'slot' => 'string'], $first->load->argumentTypes);
        $report = StatementExplanation::describe($mapping, 'pair')['read']['relations'];
        self::assertSame(['first', 'first.children', 'second', 'second.children'], array_column($report, 'path'));
        self::assertSame(['join', 'select', 'join', 'select'], array_column($report, 'load'));

        $pair = $this->mapper()->pair();
        self::assertSame([10], array_column($pair->first->children, 'id'));
        self::assertSame([11], array_column($pair->second->children, 'id'));
    }

    public function testDistinctCompositeKeysUseThePlannedChunksAndSkipCacheHits(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $load = $mapping->select('parents')->relations->selects[0]->load;
        self::assertInstanceOf(BatchSelectPlan::class, $load);
        self::assertTrue($load->composite);
        self::assertSame('forOwner', $load->selectId);
        self::assertSame('forOwners', $load->batchSelectId);
        self::assertSame(2, $load->batchChunk);
        $report = StatementExplanation::describe($mapping, 'parents')['read']['relations'][0];
        self::assertSame('batch', $report['load']);
        self::assertSame($load->batchSelectId, $report['batchSelect']);
        self::assertSame($load->batchChunk, $report['batchChunk']);

        $bindings = [];
        $this->clients->get('default')->setLogger(static function (string $kind, string $sql, ?array $args) use (&$bindings): void {
            if (str_contains($sql, 'FROM children')) {
                $bindings[] = array_values($args);
            }
        });
        $this->mapper()->single();
        self::assertSame([[1, '01'], [1, '1'], [2, '1']], $bindings);
        $bindings = [];
        $this->mapper()->parents();
        $chunks = [[0, 1, '01', 1, 1, '1'], [0, 2, '1']];
        self::assertSame([...$chunks, ...$chunks], $bindings);
        $bindings = [];
        $this->mapper()->parents();
        self::assertSame($chunks, $bindings);

        $this->mapper()->evictCollection(BatchReadParent::class . '::cached', ['owner' => 1, 'slot' => '01']);
        $bindings = [];
        $session = new SessionContext();
        $parents = BatchReadRegistry::create($this->clients, $session, $this->cache)->parents();
        self::assertSame([...$chunks, [0, 1, '01']], $bindings);
        self::assertSame([[10], [11], [20], [10], [], []], array_map(
            static fn($parent) => array_column($parent->cached, 'id'), $parents,
        ));
        self::assertSame($parents[0]->cached[0], $parents[3]->cached[0]);
        self::assertSame($parents[1]->children[0], $parents[1]->cached[0]);
        self::assertSame(['id' => true, 'children' => true, 'cached' => true], $session->snapshotMap->loadedProperties($parents[0]));
    }

    public static function relationLoads(): iterable
    {
        yield 'single' => ['single', 'children'];
        yield 'chunked' => ['parents', 'children'];
        yield 'collection cache' => ['parents', 'cached'];
        yield 'joined collection' => ['joined', 'children'];
        yield 'streamed collection' => ['streamed', 'children'];
    }

    /** @dataProvider relationLoads */
    public function testReleasedSavepointRestoresCollectionOnOuterRollback(string $method, string $field): void
    {
        $mapper = $this->mapper();
        $db = $this->clients->get('default');
        $tx = $db->getTransactionManager();
        $parent = $mapper->{$method}()[0];
        $original = $parent->{$field};
        self::assertNotEmpty($original);
        $tx->beginTransaction();
        $tx->beginTransaction();
        $db->update('DELETE FROM children WHERE owner_id = 1');
        self::assertSame($parent, $mapper->{$method}()[0]);
        self::assertSame([], $parent->{$field});
        $tx->commit();
        self::assertSame([], $parent->{$field});
        $tx->rollBack();
        self::assertSame($original, $parent->{$field});
    }

    /** @dataProvider relationLoads */
    public function testRollbackOfTheSecondaryConnectionRestoresManagedCollections(string $method, string $field): void
    {
        $owners = new PdoClient(new SqliteAccess([]));
        $owners->update('CREATE TABLE parents (seq INTEGER PRIMARY KEY, owner_id INTEGER, slot TEXT)');
        $owners->insert("INSERT INTO parents VALUES (1,1,'01')");
        $this->clients->register('owners', static fn() => $owners);
        $mapper = RemoteBatchRegistry::create($this->clients, new SessionContext(), $this->cache);
        $db = $this->clients->get('default');
        $tx = $db->getTransactionManager();
        $parent = $mapper->{$method}()[0];
        $original = $parent->{$field};
        self::assertNotEmpty($original);
        $tx->beginTransaction();
        $db->update('DELETE FROM children WHERE owner_id = 1');
        self::assertSame($parent, $mapper->{$method}()[0]);
        self::assertSame([], $parent->{$field});
        $tx->rollBack();
        self::assertSame($original, $parent->{$field});
    }

    public function testCompositeKeysMatchAcrossPdoRepresentationsAndRetainLeadingZeroes(): void
    {
        $mapper = $this->mapper();
        $edited = $mapper->forOwner(1, '01')[0];
        $edited->slot = '1';
        $parents = $mapper->parents();
        foreach ([$parents, $this->mapper()->parents()] as $read) {
            foreach (['children', 'cached'] as $field) {
                self::assertSame([[10], [11], [20], [10], [], []], array_map(
                    static fn($parent) => array_column($parent->$field, 'id'), $read,
                ));
                self::assertSame($read[0]->{$field}[0], $read[3]->{$field}[0]);
            }
        }
        self::assertSame($edited, $parents[0]->children[0]);
        self::assertSame($edited, $parents[0]->cached[0]);
        self::assertSame('1', $edited->slot);
        $relation = BatchReadParent::class . '::cached';
        $mapper->evictCollection($relation, ['slot' => '01', 'owner' => '1']);
        self::assertFalse($mapper->containsCollection($relation, ['owner' => 1, 'slot' => '01']));
        self::assertTrue($mapper->containsCollection($relation, ['owner' => 1, 'slot' => '1']));
    }

    public function testSecondarySelectKeepsDefaultValuesFromItsInterfaceNamespace(): void
    {
        $mapper = $this->mapper();
        self::assertSame([10], array_column($mapper->forOwner(), 'id'));
        self::assertSame([10], array_column($mapper->forOwner(1), 'id'));
    }

    public function testSecondarySelectHonorsDeclaredScalarArgumentTypes(): void
    {
        $parents = $this->mapper()->single();
        self::assertSame([[10], [11], [20], [10], [], []], array_map(
            static fn($parent) => array_column($parent->children, 'id'), $parents,
        ));
    }

    public function testMixedCollectionKeepsAllRowsAndValidatesBooleanArguments(): void
    {
        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings): bool {
            if ($type !== E_USER_WARNING || !str_starts_with($message, "Return type 'mixed'")) {
                return false;
            }
            $warnings[] = $message;
            return true;
        });
        try {
            $mapping = (new MappingCompiler())->compileXml(<<<'XML'
                <mapper namespace="Test\Integration" classPrefix="Flagged" interface="Test\Integration\FlaggedQueries">
                  <resultMap id="Owner" type="Test\Integration\BatchSingleParent">
                    <id property="id" column="id" cast="int"/>
                    <collection property="children" column="flag" select="children"/>
                  </resultMap>
                  <resultMap id="Item" type="Test\Integration\BatchReadNote">
                    <id property="id" column="id" cast="int"/>
                  </resultMap>
                  <select id="owner" resultMap="Owner">SELECT 1 AS id, CAST(#{flag} AS INTEGER) AS flag</select>
                  <select id="children" resultMap="Item">SELECT id FROM children WHERE owner_id=#{flag} ORDER BY id</select>
                </mapper>
                XML);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = FlaggedRegistry::create($this->clients, new SessionContext());
        self::assertSame([10, 11], array_column($mapper->owner(1)->children, 'id'));
        self::assertSame([], $mapper->owner(0)->children);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Expected boolean key');
        $mapper->owner(2);
    }

    public function testJoinedBatchDeduplicatesChildRowsWithinEachOwner(): void
    {
        $mapper = $this->mapper();
        $edited = $mapper->withNotes([1])[0];
        $edited->owner = 2;
        $parents = $mapper->joined();
        self::assertSame([[10, 11], [10, 11], [20], [10, 11], [30], []], array_map(
            static fn($parent) => array_column($parent->children, 'id'), $parents,
        ));
        self::assertSame($edited, $parents[0]->children[0]);
        self::assertSame([100, 101], array_column($edited->notes, 'id'));
        self::assertSame(2, $edited->owner);
    }

    public function testStreamedBatchReleasesConsumedSqlRowsBeforeTheLastFetch(): void
    {
        $db = $this->createMock(Client::class);
        $db->expects(self::once())->method('select')->willReturn([['seq' => 1, 'owner_id' => 1]]);
        $db->expects(self::once())->method('selectStream')->willReturnCallback(static function (): iterable {
            $extra = new \stdClass();
            $first = \WeakReference::create($extra);
            yield ['id' => 10, 'owner_id' => 1, 'slot' => 'a', 'unused' => $extra];
            unset($extra);
            yield ['id' => 11, 'owner_id' => 1, 'slot' => 'b'];
            self::assertNull($first->get(), 'The loader retained an entire row after hydration');
            yield ['id' => 12, 'owner_id' => 1, 'slot' => 'c'];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);

        $parents = BatchReadRegistry::create($clients, new SessionContext())->streamed();
        self::assertSame([10, 11, 12], array_column($parents[0]->children, 'id'));
    }

    public function testStreamedBatchUsesSqlOwnerAndRetainsPublicIterator(): void
    {
        $mapper = $this->mapper();
        $edited = $mapper->forOwner(1, '01')[0];
        $edited->owner = 2;
        $parents = $mapper->streamed();
        self::assertSame([[10, 11], [10, 11], [20], [10, 11], [30], []], array_map(
            static fn($parent) => array_column($parent->children, 'id'), $parents,
        ));
        self::assertSame($edited, $parents[0]->children[0]);
        self::assertSame($edited, iterator_to_array($mapper->streamChildren([1]))[0]);
    }
}

interface FlaggedQueries
{
    public function owner(int $flag): BatchSingleParent;
    public function children(bool $flag): mixed;
}

interface BatchReadRepository
{
    public const int FIRST_OWNER = 1;

    public function pair(): BatchReadPair;
    public function parents(): array;
    public function single(): array;
    public function joined(): array;
    public function streamed(): array;
    public function forOwner(int $owner = self::FIRST_OWNER, string $slot = BatchReadChild::FIRST_SLOT): array;
    public function forOwners(array $keys): array;
    public function withNotes(array $ids): array;
    public function streamChildren(array $ids): iterable;
}

class BatchReadParent
{
    public int $id;
    public array $children = [];
    public array $cached = [];
}

final class BatchReadPair
{
    public int $id;
    public BatchSingleParent $first;
    public BatchSingleParent $second;
}

final class BatchJoinedParent extends BatchReadParent {}
final class BatchSingleParent extends BatchReadParent {}
final class BatchStreamedParent extends BatchReadParent {}

class BatchReadChild
{
    public const string FIRST_SLOT = '01';

    public int $id;
    public int $owner;
    public string $slot;
}

final class BatchJoinedChild extends BatchReadChild
{
    public array $notes = [];
}

final class BatchReadNote
{
    public int $id;
}
