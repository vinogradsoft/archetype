<?php
declare(strict_types=1);

namespace Test\Integration\InsertIdentity;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Entry
{
    public ?int $id = null;
    public int $hydrations = 0;

    public function __construct(public string $code, private bool $changeKey = false) {}

    public function setId(int $id): void
    {
        $this->id = $this->changeKey ? $id + 1 : $id;
    }

    private function hydrateId(int $id): void
    {
        ++$this->hydrations;
        $this->setId($id);
    }

    public function rewriteId(int &$id): void
    {
        $this->id = ++$id;
    }
}

interface Repository
{
    public function byReturning(Entry $entry): int;
    public function bySelect(Entry $entry): int;
    public function byParameter(Entry $entry, string $key): int;
    public function asString(Entry $entry): string;
    public function auto(Entry $entry): int;
    public function byRow(Entry $entry): Entry;
}

/** @requires extension pdo_sqlite */
final class CodegenInsertIdentityTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration\InsertIdentity" classPrefix="Entries" interface="Test\Integration\InsertIdentity\Repository" assign="setter">
          <resultMap id="Entry" type="Test\Integration\InsertIdentity\Entry" insert="byReturning" idStrategy="generated">
            <id property="id" column="id" cast="int"/>
            <result property="code" column="code"/>
          </resultMap>
          <insert id="byReturning" keyProperty="entry.id" returning="id">
            INSERT INTO entries (id, code) VALUES (#{entry.code}, #{entry.code})
          </insert>
          <insert id="bySelect">
            INSERT INTO entries (id, code) VALUES (#{entry.code}, #{entry.code})
            <selectKey keyProperty="entry.id" resultType="int">SELECT id FROM entries WHERE code = #{entry.code}</selectKey>
          </insert>
          <insert id="byParameter" keyFromParam="key" keyProperty="entry.id">
            INSERT INTO entries (id, code) VALUES (#{key}, #{entry.code})
          </insert>
          <insert id="asString" returning="id">
            INSERT INTO entries (id, code) VALUES (#{entry.code}, #{entry.code})
          </insert>
          <insert id="byRow" resultMap="Entry" returning="*" assignToParam="entry">
            INSERT INTO entries (id, code) VALUES (#{entry.code}, #{entry.code})
          </insert>
          <insert id="auto">INSERT INTO numbered (code) VALUES (#{entry.code})</insert>
        </mapper>
        XML;

    private PdoClient $db;
    private MapperRegistry $registry;
    private EntriesMapper $mapper;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE entries (id TEXT PRIMARY KEY, code TEXT)');
        $this->db->update('CREATE TABLE numbered (id INTEGER PRIMARY KEY, code TEXT)');
        $this->mapper = $this->generate(self::XML);
    }

    private function generate(string $xml): object
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $class = __NAMESPACE__ . '\\' . $mapping->mapper->getClassPrefix() . 'Registry';
        $context = new SessionContext();
        $this->registry = new MapperRegistry([Entry::class => $class::create($clients, $context)], $context);
        return $this->registry->getMapper(Entry::class);
    }

    public static function invalidNumbers(): iterable
    {
        yield 'leading zeroes' => ['byReturning', '001'];
        yield 'overflow' => ['byReturning', '9223372036854775808'];
        yield 'numeric prefix' => ['bySelect', '7trash'];
        yield 'fraction' => ['bySelect', '12.3'];
        yield 'parameter' => ['byParameter', '00042'];
    }

    /** @dataProvider invalidNumbers */
    public function testNumericConversionCannotAliasAnotherIdentity(string $method, string $id): void
    {
        $entry = new Entry($id);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $args = $method === 'byParameter' ? [$entry, $id] : [$entry];
            $this->mapper->{$method}(...$args);
            self::fail('An integer key must round-trip.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('identity', $error->getMessage());
            self::assertNull($entry->id);
        } finally {
            $tx->rollBack();
        }
        self::assertSame([], $this->db->select('SELECT id FROM entries'));
    }

    public function testInvalidKeyFromParameterFailsBeforeExecutingSql(): void
    {
        $entry = new Entry('code');
        try {
            $this->mapper->byParameter($entry, '0042');
            self::fail('The key supplied by the caller must be checked before the INSERT.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('identity', $error->getMessage());
        }
        self::assertSame([], $this->db->select('SELECT id FROM entries'));
    }

    public function testValidIntegerAndTextKeysRetainTheirRepresentations(): void
    {
        self::assertSame(PHP_INT_MAX, $this->mapper->byReturning(new Entry((string)PHP_INT_MAX)));
        self::assertSame(-7, $this->mapper->bySelect(new Entry('-7')));
        self::assertSame(42, $this->mapper->byParameter(new Entry('param'), '42'));
        self::assertSame('001', $this->mapper->asString(new Entry('001')));
        self::assertSame('9223372036854775808', $this->mapper->asString(new Entry('9223372036854775808')));
    }

    public function testFailedGraphKeyCannotShadowAnExistingRow(): void
    {
        $this->db->insert("INSERT INTO entries VALUES ('1', 'original')");
        $entry = new Entry('001');
        $this->assertRejectedInsert($entry);
        self::assertSame([['id' => '1', 'code' => 'original']], $this->db->select('SELECT * FROM entries'));
    }

    public function testReturningRowCanUseAPrivateSetterAndRollbackViaTheBackingProperty(): void
    {
        $mapper = $this->generate(str_replace(
            ['classPrefix="Entries"', 'assign="setter"', 'cast="int"'],
            ['classPrefix="BoundKeys"', 'assign="reflection"', 'cast="int" writeAccess="setter" setter="hydrateId"'],
            self::XML,
        ));
        $entry = new Entry('42');
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame($entry, $mapper->byRow($entry));
        self::assertSame(42, $entry->id);
        self::assertSame(1, $entry->hydrations);
        $tx->rollBack();
        self::assertNull($entry->id);
        self::assertSame(1, $entry->hydrations);
        self::assertSame([], $this->db->select('SELECT id FROM entries'));
        self::assertSame(42, $mapper->byReturning($entry));
        self::assertSame(42, $entry->id);
        self::assertSame(1, $entry->hydrations);
    }

    public function testSeparateKeyAssignmentCannotCallTheSamePrivateSetter(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Entry::hydrateId()');
        (new MappingCompiler())->compileXml(str_replace(
            'cast="int"', 'cast="int" writeAccess="setter" setter="hydrateId"', self::XML,
        ));
    }

    public function testSetterCannotChangeBothTheInsertedKeyAndItsReferenceValue(): void
    {
        $this->generate(str_replace(
            ['classPrefix="Entries"', 'cast="int"'],
            ['classPrefix="ByReference"', 'cast="int" writeAccess="setter" setter="rewriteId"'],
            self::XML,
        ));
        $this->assertRejectedInsert(new Entry('12'));
        self::assertSame([], $this->db->select('SELECT id FROM entries'));
    }

    public function testSetterCannotChangeTheKeyAssignedByTheStatement(): void
    {
        $this->assertRejectedInsert(new Entry('8', true));
        self::assertSame([], $this->db->select('SELECT id FROM entries'));
    }

    public function testSetterCannotChangeTheKeyAssignedByTheGraph(): void
    {
        $this->generate(str_replace(
            ['classPrefix="Entries"', 'insert="byReturning"'],
            ['classPrefix="AutoEntries"', 'insert="auto"'],
            self::XML
        ));
        $this->assertRejectedInsert(new Entry('auto', true));
        self::assertSame([], $this->db->select('SELECT id FROM numbered'));
    }

    public function testReturningRowCannotBeRegisteredWithAnIdChangedByASetter(): void
    {
        $this->generate(str_replace(
            ['classPrefix="Entries"', 'insert="byReturning"', 'cast="int"'],
            ['classPrefix="Rows"', 'insert="byRow"', 'cast="int" writeAccess="setter"'],
            self::XML
        ));
        $this->assertRejectedInsert(new Entry('7', true));
        self::assertSame([], $this->db->select('SELECT id FROM entries'));
    }

    private function assertRejectedInsert(Entry $entry): void
    {
        $work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
        $work->add($entry);
        try {
            $work->flush();
            self::fail('No object may be registered under a different key from the inserted row.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('identity', $error->getMessage());
        }
        self::assertNull($entry->id);
        self::assertSame([], $this->registry->getIdentityMap()->getAll());
        foreach (['1', '2', '8', '9'] as $key) {
            self::assertNull($this->registry->getSnapshotMap()->get(Entry::class, $key));
        }
    }
}
