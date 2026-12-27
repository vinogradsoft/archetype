<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\CollectionBatch;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\CollectionOwners;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @group security */
final class CodegenCollectionCacheContractTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Generated\ListContract" classPrefix="Example" interface="Test\Integration\ContractReader">
          <resultMap id="Owner" type="Test\Integration\ContractOwner">
            <id property="seq" column="seq"/>
            <collection property="contractItems" select="one" column="owner" batch="true" selectBatchId="many"
                        batchPositionColumn="list_pos" batchChunk="2" cacheUsage="read_write" cacheRegion="lists"/>
          </resultMap>
          <resultMap id="Member" type="Test\Integration\ContractMember" cacheUsage="read_write" cacheRegion="members">
            <id property="id" column="id"/>
            <result property="owner" column="owner"/>
          </resultMap>
          <select id="all" resultMap="Owner">SELECT seq, owner FROM parents ORDER BY seq</select>
          <select id="one" resultMap="Member">SELECT id, owner FROM children WHERE owner = #{arg} ORDER BY id</select>
          <select id="many" resultMap="Member">
            <foreach collection="keys" item="k" index="p" separator=" UNION ALL ">
              SELECT #{p} AS list_pos, id, owner FROM children WHERE owner = #{k}
            </foreach>
            ORDER BY list_pos, id
          </select>
        </mapper>
        XML;
    private const string IN = <<<'XML'
        <select id="many" resultMap="Member">
          SELECT id, owner FROM children WHERE owner IN
          <foreach collection="keys" item="k" open="(" close=")" separator=",">#{k}</foreach>
          ORDER BY owner, id
        </select>
        XML;

    private const string RELATION = ContractOwner::class . '::contractItems';

    private PdoClient $db;
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;
    private array $calls = [];

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE parents(seq INTEGER, owner)');
        $this->db->update('CREATE TABLE children(id INTEGER, owner)');
        $this->db->insert('INSERT INTO parents VALUES (1,1),(2,2),(3,3)');
        $this->db->insert('INSERT INTO children VALUES (10,1),(20,2),(30,3)');
        $this->db->setLogger(function ($kind, $sql, $args): void {
            if ($kind === 'select') {
                $this->calls[] = [$sql, array_values($args ?? [])];
            }
        });
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
    }

    private static function withBatch(string $sql): string
    {
        return substr(self::XML, 0, strpos(self::XML, '<select id="many"')) . $sql . '</mapper>';
    }

    public static function invalid(): iterable
    {
        $in = self::withBatch(self::IN);
        $exact = str_replace('batchPositionColumn="list_pos"', 'keyComparison="exactInteger"', $in);
        yield 'ambiguous' => [str_replace('batchPositionColumn="list_pos"', '', $in), 'batchPositionColumn or declare'];
        yield 'unprojected' => [$in, "must project batchPositionColumn 'list_pos'"];
        yield 'both' => [str_replace('batchChunk="2"', 'keyComparison="exactInteger"', self::XML), 'excludes keyComparison'];
        yield 'used by ID' => [str_replace('batchPositionColumn="list_pos"', 'batchPositionColumn="ID"', self::XML), 'conflicts'];
        yield 'two clients' => [str_replace('id="many"', 'id="many" client="elsewhere"', self::XML), 'same resultMap and client'];
        yield 'two maps' => [str_replace('id="one" resultMap="Member"', 'id="one" resultMap="Owner"', self::XML), 'same resultMap'];
        yield 'expression' => [str_replace('owner = #{arg}', 'ABS(owner) = ABS(#{arg})', $exact), 'cannot prove exactInteger'];
        yield 'wrong membership' => [str_replace('owner IN', 'id IN', $exact), 'cannot prove exactInteger'];
        yield 'different order' => [str_replace('ORDER BY owner, id', 'ORDER BY owner, id DESC', $exact), 'cannot prove exactInteger'];
        yield 'mixed expression' => [str_replace('>#{k}</foreach>', '>ABS(#{k})</foreach>', $exact), 'cannot prove exactInteger'];
        yield 'global limit' => [str_replace('ORDER BY owner, id', 'ORDER BY owner, id LIMIT 2', $exact), 'cannot prove exactInteger'];
        yield 'wrong projection' => [str_replace('SELECT id, owner FROM children WHERE owner IN',
            'SELECT id, id AS owner FROM children WHERE owner IN', $exact), 'cannot prove exactInteger'];
        yield 'direct with position' => [str_replace('batch="true" selectBatchId="many"', '', self::XML), 'requires batch'];
        yield 'association' => [str_replace('<collection ', '<association ', self::XML), 'require a collection'];
    }

    /** @dataProvider invalid */
    public function testBothCompilerEntrypointsRejectUnprovenShapes(string $xml, string $message): void
    {
        foreach (['validateXml', 'compileXml'] as $method) {
            try {
                (new MappingCompiler())->$method($xml);
                self::fail('Accepted invalid collection');
            } catch (MappingException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        self::assertSame([], $this->calls);
    }

    public function testAttributeBatchAndXmlHaveTheSameContract(): void
    {
        $xml = self::withBatch('');
        foreach ([null, SqlDialect::Sqlite, SqlDialect::PgSql, SqlDialect::MySql, SqlDialect::MariaDb] as $dialect) {
            $prefix = $dialect?->name ?? 'Auto';
            $mapping = (new MappingCompiler())->compileXml(
                str_replace('classPrefix="Example"', 'classPrefix="Attr' . $prefix . '"', $xml),
                ContractReader::class, hybrid: new Mapper('Test\Generated\ListContract'), dialect: $dialect,
            );
            self::assertSame('list_pos', $mapping->select('all')->relations->selects[0]->load->positionColumn);
            if ($dialect !== null && $dialect !== SqlDialect::Sqlite) {
                continue;
            }
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $this->calls = [];
            $registry = $mapping->symbols->registry;
            $api = $registry::create($this->clients, new SessionContext(), $this->cache);
            self::assertSame([[10], [20], [30]], self::ids($api->all()));
            self::assertSame([[], [0, 1, 1, 2], [0, 3]], array_column($this->calls, 1));
            self::assertStringContainsString('UNION ALL', $this->calls[1][0]);
        }
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('batchPositionColumn or declare');
        (new MappingCompiler())->compileXml(str_replace('batchPositionColumn="list_pos"', '', $xml),
            ContractReader::class, hybrid: new Mapper('Test\Generated\ListContract'));
    }

    private static function ids(array $owners): array
    {
        return array_map(static fn(ContractOwner $owner) => array_column(
            is_array($owner->contractItems) ? $owner->contractItems : iterator_to_array($owner->contractItems), 'id',
        ), $owners);
    }

    public static function invalidPositions(): iterable
    {
        foreach ([null, false, true, -1, 1.0, 0.5, '01', ' 0', '+0', '-0', '1.0', '0e0', 2, PHP_INT_MAX . '0'] as $bad) {
            yield [ ['pos' => $bad] ];
        }
        yield [[]];
    }

    /** @dataProvider invalidPositions */
    public function testPositionIsCanonicalAndLocalToTheChunk(array $row): void
    {
        $this->expectException(\UnexpectedValueException::class);
        iterator_to_array(CollectionBatch::positioned(
            ['a' => ['x' => 10], 'b' => ['x' => 30]], 2, 'pos', static fn() => [$row], 'Owner.contractItems',
        ));
    }

    public function testRepeatedPositionsAreCountedAsPhysicalBindings(): void
    {
        $xml = str_replace('batchChunk="2"', 'batchChunk="999"', self::XML);
        $compiler = new MappingCompiler();
        self::assertSame(500, $compiler->compileXml($xml)->select('all')->relations->selects[0]->load->batchChunk);
        $many = str_replace('owner = #{k}', 'owner = #{k}' . str_repeat(' AND #{p} >= 0', 98), $xml);
        self::assertSame(327, $compiler->compileXml($many)->select('all')->relations->selects[0]->load->batchChunk);
    }

    public function testPositionDoesNotHaveToProjectTheOwnerKey(): void
    {
        $xml = strtr(self::XML, [
            'classPrefix="Example"' => 'classPrefix="WithoutForeignKey"',
            '<result property="owner" column="owner"/>' => '',
            'id, owner FROM children' => 'id FROM children',
        ]);
        $registry = CollectionOwners::generate($xml);
        self::assertSame([[10], [20], [30]], self::ids($registry::create($this->clients, new SessionContext())->all()));
    }

    public function testIntegerKeysAreCheckedWithinEachTupleAndChunk(): void
    {
        $args = ['a' => ['one' => 1, 'two' => 2], 'b' => ['one' => 2, 'two' => 1]];
        $rows = CollectionBatch::integers($args, 1, ['x', 'y'], static fn() => [['x' => '1', 'y' => 2]], 'Owner.contractItems');
        self::assertSame('a', $rows->key());
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('outside the current chunk');
        $rows->next();
    }

    public function testARejectedSecondChunkDoesNotPublishTheFirst(): void
    {
        $registry = CollectionOwners::generate(strtr(self::XML, [
            'classPrefix="Example"' => 'classPrefix="InvalidPosition"',
            '#{p} AS list_pos' => 'CASE WHEN owner = 3 THEN 1 ELSE #{p} END AS list_pos',
        ]));
        $api = $registry::create($this->clients, new SessionContext(), $this->cache);
        try {
            $api->all();
            self::fail('Missed invalid position');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('Owner.contractItems via many', $e->getMessage());
            self::assertStringContainsString('outside the current chunk', $e->getMessage());
        }
        self::assertCount(3, $this->calls);
        foreach ([1,2,3] as $arg) {
            self::assertFalse($api->containsCollection(self::RELATION, compact('arg')));
        }
    }

    public function testNoCacheDeclarationStillDistinguishesTextAndNumberInBothOrders(): void
    {
        $this->db->update("UPDATE children SET owner = '1' WHERE id = 20");
        foreach (['Plain' => '', 'PlainBatch' => 'batch="true" selectBatchId="many" batchPositionColumn="list_pos"'] as $mode => $options) {
            $xml = str_replace('cacheUsage="read_write" cacheRegion="lists"', '', self::mode($mode, $options));
            $registry = CollectionOwners::generate($xml);
            foreach ([[1, '1'], ['1', 1]] as [$first, $second]) {
                $this->db->update('UPDATE parents SET owner = CASE seq WHEN 1 THEN ? WHEN 2 THEN ? ELSE 3 END', [$first, $second]);
                $this->calls = [];
                $reader = $registry::create($this->clients, new SessionContext());
                self::assertSame(is_int($first) ? [[10], [20], [30]] : [[20], [10], [30]], self::ids($reader->all()));
                self::assertSame($mode === 'Plain' ? [[], [$first], [$second], [3]] : [[], [0, $first, 1, $second, 2, 3]],
                    array_column($this->calls, 1));
            }
        }
    }

    public function testSqlFailureInALaterChunkDoesNotRetryOrPublish(): void
    {
        $registry = CollectionOwners::generate(strtr(self::XML, [
            'classPrefix="Example"' => 'classPrefix="FailedChunk"',
            '#{p} AS list_pos' => 'CASE WHEN owner = 3 THEN ABS(-9223372036854775808) ELSE #{p} END AS list_pos',
        ]));
        $api = $registry::create($this->clients, new SessionContext(), $this->cache);
        try {
            $api->all();
            self::fail('Expected integer overflow from SQLite');
        } catch (\PDOException $error) {
            self::assertStringContainsString('overflow', $error->getMessage());
        }
        self::assertCount(3, $this->calls);
        foreach ([1, 2, 3] as $arg) {
            self::assertFalse($api->containsCollection(self::RELATION, compact('arg')));
        }
    }

    public function testSameRootCannotNameDifferentArguments(): void
    {
        $registry = CollectionOwners::generate(self::XML);
        $this->db->insert('INSERT INTO parents VALUES (1,2)');
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Conflicting owner arguments');
        $registry::create($this->clients, new SessionContext(), $this->cache)->all();
    }

    public static function modes(): iterable
    {
        yield 'direct' => ['Direct', ''];
        yield 'lazy' => ['Lazy', 'lazy="true" collectionClass="ArrayObject"'];
        yield 'batch' => ['Batch', 'batch="true" selectBatchId="many" batchPositionColumn="list_pos"'];
    }

    private static function mode(string $name, string $options): string
    {
        $xml = substr(self::XML, 0, strpos(self::XML, 'batch="true"')) . $options . ' '
            . substr(self::XML, strpos(self::XML, 'cacheUsage="read_write"'));
        return str_replace('classPrefix="Example"', 'classPrefix="' . $name . '"', $xml);
    }

    /** @dataProvider modes */
    public function testSharedChildWithOneBackrefFailsBeforeItsListIsPublished(string $mode, string $options): void
    {
        $registry = CollectionOwners::generate(self::mode('Exclusive' . $mode, $options . ' backref="parent"'));
        $this->db->update('UPDATE children SET id = 10 WHERE owner = 2');
        $api = $registry::create($this->clients, new SessionContext(), $this->cache);
        try {
            self::ids($api->all());
            self::fail('A single backref cannot name two owners');
        } catch (\UnexpectedValueException $e) {
            self::assertStringContainsString('backref', $e->getMessage());
        }
        self::assertFalse($api->containsCollection(self::RELATION, ['arg' => 2]));
        self::assertSame($mode !== 'Batch', $api->containsCollection(self::RELATION, ['arg' => 1]));
    }

    /** @dataProvider modes */
    public function testRollbackDuringSelectCannotPublishAnUncommittedEmptyList(string $mode, string $options): void
    {
        $registry = CollectionOwners::generate(self::mode('Exclusive' . $mode, $options . ' backref="parent"'));
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->delete('DELETE FROM children WHERE owner = 1');
        $this->db->setLogger(static function (string $kind, string $sql) use ($tx): void {
            if ($kind === 'select' && str_contains($sql, 'FROM children') && $tx->getLevel() > 0) {
                $tx->rollBack();
            }
        });
        $api = $registry::create($this->clients, new SessionContext(), $this->cache);
        try {
            self::ids($api->all());
            self::fail('The original read transaction ended');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level changed', $error->getMessage());
        }
        self::assertFalse($api->containsCollection(self::RELATION, ['arg' => 1]));
        $reader = $registry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame([[10], [20], [30]], self::ids($reader->all()));
    }

    public static function eager(): iterable
    {
        yield 'batch' => [self::XML];
        yield 'direct' => [self::mode('RollbackDirect', '')];
    }

    /** @dataProvider eager */
    public function testRollbackDuringSelectAssignmentCannotTurnABypassIntoAMiss(string $xml): void
    {
        $registry = CollectionOwners::generate($xml);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->delete('DELETE FROM children');
        ContractOwner::$onAssignment = static function () use ($tx): void {
            if ($tx->getLevel() > 0) {
                $tx->rollBack();
            }
        };
        $api = $registry::create($this->clients, new SessionContext(), $this->cache);
        try {
            $api->all();
            self::fail('The original read transaction ended');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level changed', $error->getMessage());
        } finally {
            ContractOwner::$onAssignment = null;
        }
        self::assertFalse($api->containsCollection(self::RELATION, ['arg' => 1]));
        $reader = $registry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame([[10], [20], [30]], self::ids($reader->all()));
    }

    /** @dataProvider modes */
    public function testFailedHydrationCannotPublishAList(string $mode, string $options): void
    {
        $registry = CollectionOwners::generate(self::mode('Exclusive' . $mode, $options . ' backref="parent"'));
        $this->db->update("UPDATE children SET id = 'bad' WHERE owner = 1");
        $api = $registry::create($this->clients, new SessionContext(), $this->cache);
        try {
            self::ids($api->all());
            self::fail('Expected an invalid integer property');
        } catch (\TypeError) {
            self::assertFalse($api->containsCollection(self::RELATION, ['arg' => 1]));
        }
    }
}

interface ContractReader
{
    public function all(): array;
    public function one($arg): array;

    #[Select(<<<'SQL'
        <foreach collection="keys" item="key" index="i" separator=" UNION ALL ">
            SELECT #{i} AS list_pos, id, owner FROM children WHERE owner = #{key}
        </foreach> ORDER BY list_pos, id
        SQL)]
    #[ResultMap('Member')]
    public function many(array $keys): array;
}

final class ContractOwner
{
    public int $seq;
    public static ?\Closure $onAssignment = null;
    public array|\ArrayObject $contractItems {
        set {
            $this->contractItems = $value;
            if (self::$onAssignment !== null) {
                (self::$onAssignment)();
            }
        }
    }
}

final class ContractMember
{
    public int $id;
    public mixed $owner;
    public ?ContractOwner $parent = null;
}
