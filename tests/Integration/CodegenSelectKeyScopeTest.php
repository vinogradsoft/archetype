<?php
declare(strict_types=1);

namespace Test\Integration\SelectKeyScope;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\InsertOptionsIr;
use Archetype\Codegen\Ir\SelectKeyIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Item
{
    public ?int $id = null;
    public ?int $org = null;
    public int $enabled = 1;
    public string $code = 'same';
}

interface Writer
{
    public function save(Item $item, int $__tenant, int $actor, int $item__code): int;
}

interface GraphWriter
{
    public function save(Item $item, int $tenant, int $enabled): int;
}

interface WithoutFilter
{
    public function save(string $code): int;
}

interface Keys
{
    public function optional(Item $item, int $tenant, int $visible): ?int;
    public function supplied(int $id, int $tenant): int;
    public function returned(int $tenant): int;
    public function generated(int $tenant): int;
}

/** @group security */
final class CodegenSelectKeyScopeTest extends TestCase
{
    private const string TENANT = 'tenantColumn="org_id" tenantParam="tenant"';
    private const string FILTER = 'globalFilter="enabled = #{visible}"';
    private const string SOFT = 'softDeleteColumn="deleted_at"';
    private const string QUERY = 'SELECT id FROM items WHERE code = #{code} OR code IS NULL ORDER BY id LIMIT 1';
    private const string WRITE = <<<'XML'
        <mapper namespace="Test\Generated\ScopedItem" interface="Test\Integration\SelectKeyScope\Writer"
                tenantColumn="i.org_id" tenantParam="__tenant" auditCreatedByColumn="creator" auditActorParam="actor"
                globalFilter="i.enabled = #{item__code} OR i.enabled = 2" softDeleteColumn="i.deleted_at">
          <insert id="save" client="catalog">
            INSERT INTO items (code) VALUES (#{item.code})
            <selectKey keyProperty="item.id" resultType="int">
              SELECT i.id FROM items AS i WHERE i.code = #{item.code} ORDER BY i.id LIMIT 1
            </selectKey>
          </insert>
        </mapper>
        XML;
    private const string GRAPH = <<<'XML'
        <mapper namespace="Test\Generated\KeyGraph" interface="Test\Integration\SelectKeyScope\GraphWriter"
                tenantColumn="org_id" tenantParam="tenant" globalFilter="enabled = #{enabled}">
          <resultMap id="Entry" type="Test\Integration\SelectKeyScope\Item" insert="save" idStrategy="generated">
            <id property="id" column="id" cast="int"/>
            <result property="code" column="code"/>
            <result property="org" column="org_id"/>
            <result property="enabled" column="enabled"/>
          </resultMap>
          <insert id="save" client="catalog">
            INSERT INTO items (code) VALUES (#{item.code})
            <selectKey keyProperty="item.id">SELECT id FROM items WHERE code = #{item.code} ORDER BY id LIMIT 1</selectKey>
          </insert>
        </mapper>
        XML;

    private PdoClient $db;
    private ClientRegistry $clients;
    private array $calls = [];

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE items (id INTEGER PRIMARY KEY, code TEXT, org_id INT DEFAULT 7,'
            . ' enabled INT DEFAULT 1, deleted_at INT, creator INT)');
        $this->clients = new ClientRegistry();
        $this->clients->register('catalog', fn() => $this->db);
    }

    private function mapper(CompiledMapping $mapping, ?SessionContext $context = null): object
    {
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->calls[] = [$kind, $sql, $params];
        });
        return ($mapping->symbols->registry)::create($this->clients, $context ?? new SessionContext());
    }

    public static function policies(): iterable
    {
        $foreign = "(1, 'same', 8, 1, NULL)";
        $hidden = "(2, 'same', 7, 0, NULL)";
        $deleted = "(3, 'same', 7, 1, 10)";
        $all = self::TENANT . ' ' . self::FILTER . ' ' . self::SOFT;
        yield 'tenant' => ['Tenant', self::TENANT, '', $foreign, 2, ['tenant' => 7], 'org_id = :tenant'];
        yield 'filter' => ['Filter', self::FILTER, '', $hidden, 3, ['visible' => 1], 'enabled = :visible'];
        yield 'soft delete' => ['Soft', self::SOFT, '', $deleted, 4, [], 'deleted_at IS NULL'];
        yield 'combined' => ['Combined', $all, '', "$foreign, $hidden, $deleted", 4,
            ['tenant' => 7, 'visible' => 1], 'org_id = :tenant AND enabled = :visible AND deleted_at IS NULL'];
        yield 'tenant disabled' => ['Disabled', $all, 'applyTenantScope="false"', "$hidden, $deleted", 4,
            ['visible' => 1], 'enabled = :visible AND deleted_at IS NULL'];
        yield 'unscoped' => ['Unscoped', '', '', $foreign, 1, [], ''];
    }

    /** @dataProvider policies */
    public function testKeyAndOrdinaryReadUseTheSameRows(
        string $name, string $policies, string $options, string $rows, int $expected, array $arguments, string $predicate,
    ): void {
        $query = self::QUERY;
        $xml = <<<XML
            <mapper namespace="Test\\Generated\\Key{$name}" {$policies}>
              <insert id="save" client="catalog" {$options}>
                INSERT INTO items (code) VALUES (#{code})
                <selectKey resultType="int">{$query}</selectKey>
              </insert>
              <select id="find" client="catalog" resultType="int" {$options}>{$query}</select>
            </mapper>
            XML;
        $this->db->insert("INSERT INTO items (id, code, org_id, enabled, deleted_at) VALUES {$rows}");
        $mapping = (new MappingCompiler())->compileXml($xml);
        $mapper = $this->mapper($mapping);
        $args = ['code' => 'same'] + $arguments;
        $id = $mapper->save(...$args);
        self::assertCount(2, $this->calls);
        self::assertSame($expected, $mapper->find(...$args));
        self::assertSame($expected, $id);
        self::assertSame(array_keys($args), $mapping->dml('save')->parameterOrder);
        $insert = isset($args['tenant']) ? 'INSERT INTO items (code, org_id) VALUES (:code, :tenant)'
            : 'INSERT INTO items (code) VALUES (:code)';
        self::assertSame(['insert', $insert, array_diff_key($args, ['visible' => true])], $this->calls[0]);
        $where = $predicate === '' ? 'code = :code OR code IS NULL' : "(code = :code OR code IS NULL) AND {$predicate}";
        self::assertSame("SELECT id FROM items WHERE {$where} ORDER BY id LIMIT 1", $this->calls[1][1]);
        self::assertSame($this->calls[2], $this->calls[1]);
        self::assertSame($this->calls[1][1], $mapping->dml('save')->sql->selectKey->primary->sql);
        self::assertNull($mapping->dml('save')->sql->selectKey->primary->deferred);
    }

    public function testScopedKeyHasItsOwnBindingsAndReversibleAssignment(): void
    {
        $this->db->insert("INSERT INTO items VALUES (1, 'same', 8, 1, NULL, 3), (2, 'same', 7, 0, NULL, 4),"
            . " (3, 'same', 7, 1, 10, 5)");
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft(self::WRITE, dialect: SqlDialect::Sqlite);
        $compiler->validateDraft($draft);
        $mapping = $compiler->compileDraft($draft);
        $generator = new StubGenerator();
        self::assertSame(
            $generator->generate($compiler->compileXml(self::WRITE, dialect: SqlDialect::Sqlite))->all(),
            $generator->generate($mapping)->all(),
        );
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$mapping], $this->clients, true));
        $mapper = $this->mapper($mapping);
        $entry = new Item();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            self::assertSame(4, $mapper->save($entry, 7, 42, 1));
            self::assertSame(4, $entry->id);
            $read = 'SELECT i.id FROM items AS i WHERE i.code = :item__code_1 AND i.org_id = :p__tenant'
                . ' AND (i.enabled = :item__code OR i.enabled = 2) AND i.deleted_at IS NULL ORDER BY i.id LIMIT 1';
            self::assertSame([
                ['insert', 'INSERT INTO items (code, creator, org_id) VALUES (:item__code, :actor, :p__tenant)',
                    ['item__code' => 'same', 'p__tenant' => 7, 'actor' => 42]],
                ['select', $read, ['item__code_1' => 'same', 'item__code' => 1, 'p__tenant' => 7]],
            ], $this->calls);
            $explain = StatementExplanation::describe($mapping, 'save')['selectKey'];
            self::assertSame('i.org_id', $explain['policies']['tenantColumn']);
            self::assertSame($read, $explain['variants']['sqlite']['sql']);
            self::assertSame([
                ['key' => 'item__code_1', 'source' => 'item.code'],
                ['key' => 'item__code', 'source' => 'item__code'],
                ['key' => 'p__tenant', 'source' => '__tenant'],
            ], $explain['variants']['sqlite']['bindings']);
        } finally {
            $tx->rollBack();
        }
        self::assertNull($entry->id);
        self::assertSame([1, 2, 3], array_column($this->db->select('SELECT id FROM items ORDER BY id'), 'id'));
    }

    public function testKeyAddedToTheDraftInheritsTheSameReadPolicies(): void
    {
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft(<<<'XML'
            <mapper namespace="Test\Generated\ComposedKeys" tenantColumn="org_id" tenantParam="tenant"
                    globalFilter="enabled = #{visible}" softDeleteColumn="deleted_at"/>
            XML);
        $draft->mapper->addStatement(new StatementIr(
            'insert', 'save', "INSERT INTO items (code) VALUES ('same')", 'catalog',
            insert: new InsertOptionsIr(new SelectKeyIr('SELECT MIN(id) FROM items', resultType: 'int'),
                policyValues: ['org_id' => ':tenant']),
            tenantColumn: 'org_id', tenantParam: 'tenant',
        ));
        $checked = $compiler->validateDraft($draft)->getStatement('save');
        self::assertSame(['visible'], $checked->insert->selectKey->inputs->params);
        self::assertSame([], $draft->mapper->getStatement('save')->insert->selectKey->inputs->params);
        $this->db->insert("INSERT INTO items (code, org_id) VALUES ('same', 8)");
        $mapper = $this->mapper($compiler->compileDraft($draft));
        self::assertSame(2, $mapper->save(tenant: 7, visible: 1));
        self::assertSame(['select', 'SELECT MIN(id) FROM items WHERE org_id = :tenant'
            . ' AND enabled = :visible AND deleted_at IS NULL', ['visible' => 1, 'tenant' => 7]], $this->calls[1]);
    }

    public function testNoVisibleRowDoesNotAssignAnotherKeyAndTheInsertCanBeRolledBack(): void
    {
        $this->db->insert("INSERT INTO items (code, org_id, enabled) VALUES ('same', 8, 9)");
        $mapper = $this->mapper((new MappingCompiler())->compileXml(self::WRITE, dialect: SqlDialect::Sqlite));
        $entry = new Item();
        $entry->id = 99;
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $mapper->save($entry, 7, 42, 9);
            self::fail('An excluded row cannot supply the required key');
        } catch (\RuntimeException $error) {
            self::assertSame('No key returned for save', $error->getMessage());
            self::assertSame(99, $entry->id);
            self::assertSame(['insert', 'select'], array_column($this->calls, 0));
            self::assertCount(2, $this->db->select('SELECT id FROM items'));
        } finally {
            $tx->rollBack();
        }
        self::assertSame([['org_id' => 8]], $this->db->select('SELECT org_id FROM items'));
    }

    public function testGraphSuppliesTenantAndFilterFieldAndTracksOnlyTheReturnedKey(): void
    {
        $this->db->insert("INSERT INTO items (code, org_id, enabled) VALUES ('same', 8, 1), ('same', 7, 0)");
        $session = new SessionContext(tenant: 7);
        $mapper = $this->mapper((new MappingCompiler())->compileXml(self::GRAPH), $session);
        $registry = new MapperRegistry([Item::class => $mapper], $session);
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $entry = new Item();
        $work->add($entry);
        $work->flush();
        $work->flush();
        self::assertSame(['insert', 'select'], array_column($this->calls, 0));
        self::assertSame(['item__code' => 'same', 'enabled' => 1, 'tenant' => 7], $this->calls[1][2]);
        self::assertSame([3, 7], [$entry->id, $entry->org]);
        self::assertSame($entry, $session->identityMap->get(Item::class, '3'));
        self::assertSame(3, $session->snapshotMap->get(Item::class, '3')['id']);
        self::assertNull($session->identityMap->get(Item::class, '1'));
        self::assertNull($session->snapshotMap->get(Item::class, '2'));
    }

    public function testGraphCanRetryAfterTheKeyIsFilteredOut(): void
    {
        $this->db->insert("INSERT INTO items (code, org_id, enabled) VALUES ('same', 8, 0)");
        $session = new SessionContext(tenant: 7);
        $mapper = $this->mapper((new MappingCompiler())->compileXml(self::GRAPH), $session);
        $registry = new MapperRegistry([Item::class => $mapper], $session);
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $entry = new Item();
        $entry->enabled = 0;
        $work->add($entry);
        try {
            $work->flush();
            self::fail('Expected a missing key to roll back the graph insert');
        } catch (\RuntimeException $error) {
            self::assertSame('No key returned for save', $error->getMessage());
        }
        self::assertNull($entry->id);
        self::assertNull($session->identityMap->get(Item::class, '1'));
        self::assertNull($session->snapshotMap->get(Item::class, '1'));
        self::assertSame(1, $work->pendingCount());
        self::assertSame(['insert', 'select'], array_column($this->calls, 0));
        self::assertSame([['org_id' => 8]], $this->db->select('SELECT org_id FROM items'));
        $entry->enabled = 1;
        $work->flush();
        self::assertSame(0, $work->pendingCount());
        self::assertSame(2, $entry->id);
        self::assertSame($entry, $session->identityMap->get(Item::class, '2'));
    }

    public function testDynamicInsertDoesNotDeferTheStaticKeyPredicate(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\DynamicKeyWrite" tenantColumn="org_id" tenantParam="tenant"
                    globalFilter="enabled = #{visible}">
              <insert id="save" client="catalog">
                INSERT INTO items (code <if test="active != null">, enabled</if>)
                VALUES (#{code} <if test="active != null">, #{active}</if>)
                <selectKey resultType="int">SELECT id FROM items WHERE code = #{code} ORDER BY id LIMIT 1</selectKey>
              </insert>
            </mapper>
            XML);
        $mapper = $this->mapper($mapping);
        self::assertSame(1, $mapper->save(code: 'same', tenant: 7, active: null, visible: 1));
        self::assertSame(2, $mapper->save(code: 'same', tenant: 7, active: 0, visible: 0));
        self::assertNotNull($mapping->dml('save')->sql->primary->deferred);
        self::assertNull($mapping->dml('save')->sql->selectKey->primary->deferred);
        self::assertSame($this->calls[1][1], $this->calls[3][1]);
        self::assertSame(['code' => 'same', 'visible' => 0, 'tenant' => 7], $this->calls[3][2]);
        self::assertArrayNotHasKey('visible', $this->calls[2][2]);
    }

    public function testZeroRowsAndOtherKeySourcesDoNotTriggerAnotherRead(): void
    {
        $this->db->update('CREATE UNIQUE INDEX item_code ON items (code, org_id)');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\LocalKeys" interface="Test\Integration\SelectKeyScope\Keys"
                    tenantColumn="org_id" tenantParam="tenant" globalFilter="enabled = #{visible}" softDeleteColumn="deleted_at">
              <insert id="optional" client="catalog">
                INSERT OR IGNORE INTO items (code) VALUES (#{item.code})
                <selectKey keyProperty="item.id">SELECT id FROM items WHERE code = #{item.code}</selectKey>
              </insert>
              <insert id="supplied" client="catalog">
                INSERT INTO items (id) VALUES (#{id})
                <selectKey keyFromParam="id"/>
              </insert>
              <insert id="returned" client="catalog" returning="id">INSERT INTO items (code) VALUES ('two')</insert>
              <insert id="generated" client="catalog">INSERT INTO items (code) VALUES ('three')</insert>
            </mapper>
            XML);
        $mapper = $this->mapper($mapping);
        self::assertSame(11, $mapper->supplied(11, 7));
        self::assertSame(12, $mapper->returned(7));
        self::assertSame(13, $mapper->generated(7));
        $entry = new Item();
        self::assertNull($mapper->optional($entry, 7, 0));
        self::assertNull($mapper->optional($entry, 7, 1));
        self::assertNull($entry->id);
        self::assertSame(['insert', 'insert', 'insert', 'insert', 'select', 'insert'], array_column($this->calls, 0));
    }

    public static function sqliteTargets(): iterable
    {
        yield 'auto' => [null];
        yield 'fixed' => [SqlDialect::Sqlite];
    }

    /** @dataProvider sqliteTargets */
    public function testConnectionAndBoundKeysNeedNoFilterArguments(?SqlDialect $dialect): void
    {
        $prefix = $dialect === null ? 'KeyAuto' : 'KeyFixed';
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\\Generated\\{$prefix}" tenantColumn="org_id" tenantParam="tenant"
                    globalFilter="enabled = #{unused}" softDeleteColumn="deleted_at">
              <insert id="localKey" client="catalog">
                INSERT INTO items (code) VALUES (#{code})
                <selectKey resultType="int">SELECT /* FROM items */ last_insert_rowid() AS id</selectKey>
              </insert>
              <insert id="bound" client="catalog">
                INSERT INTO items (id) VALUES (#{id})
                <selectKey resultType="int">SELECT #{id} + 0</selectKey>
              </insert>
            </mapper>
            XML, dialect: $dialect);
        $mapper = $this->mapper($mapping);
        self::assertSame(1, $mapper->localKey('same', 7));
        self::assertSame(9, $mapper->bound(9, 7));
        self::assertSame(['select', 'SELECT /* FROM items */ last_insert_rowid() AS id', null], $this->calls[1]);
        self::assertSame(['select', 'SELECT :id + 0', ['id' => 9]], $this->calls[3]);
        self::assertSame(['code', 'tenant'], $mapping->dml('localKey')->parameterOrder);
        self::assertSame(['sqlite'], StatementExplanation::describe($mapping, 'localKey')['selectKey']['dialects']);
    }

    public function testAutoChecksTheFunctionDialectBeforeInserting(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\KeyWrongClient" softDeleteColumn="deleted_at">
              <insert id="save" client="catalog">INSERT INTO items (code) VALUES ('new')
                <selectKey>SELECT LAST_INSERT_ID()</selectKey>
              </insert>
            </mapper>
            XML);
        $diagnostics = SqlDiagnostics::validate([$mapping], $this->clients, true);
        self::assertTrue($diagnostics['stopped']);
        self::assertStringContainsString('selectKey for insert save requires mysql or mariadb', $diagnostics['errors'][0]);
        $mapper = $this->mapper($mapping);
        try {
            $mapper->save();
            self::fail('Incompatible selectKey must stop before the INSERT');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('selectKey for insert save', $error->getMessage());
        }
        self::assertSame([], $this->calls);
        self::assertSame([], $this->db->select('SELECT id FROM items'));
    }

    public function testAutoCannotConfirmAConnectionFunctionForAnUnknownProvider(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('insert');
        $client->expects(self::never())->method('select');
        $this->clients->register('unknown', static fn() => $client);
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\UnknownKeyClient" globalFilter="enabled = 1">
              <insert id="save" client="unknown">INSERT INTO items (code) VALUES ('same')
                <selectKey resultType="int">SELECT last_insert_rowid()</selectKey>
              </insert>
            </mapper>
            XML);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("selectKey for insert save requires sqlite connection syntax, got 'unknown'");
        $this->mapper($mapping)->save();
    }

    public function testKeyReadsStayOnPrimaryWhenStickyReadsAreDisabled(): void
    {
        $replica = new PdoClient(new SqliteAccess([]));
        $replica->update('CREATE TABLE items (id INTEGER PRIMARY KEY, org_id INT)');
        $replica->insert('INSERT INTO items VALUES (99, 7)');
        $this->clients->register('writer', fn() => $this->db);
        $this->clients->register('reader', fn() => $replica);
        $this->clients->registerReadWrite('catalog', 'writer', 'reader', 0.0);
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\SplitKeys" tenantColumn="org_id" tenantParam="tenant">
              <insert id="byRow" client="catalog">INSERT INTO items (code) VALUES ('same')
                <selectKey resultType="int">SELECT MAX(id) FROM items</selectKey>
              </insert>
              <insert id="bySession" client="catalog">INSERT INTO items (code) VALUES ('another')
                <selectKey resultType="int">SELECT last_insert_rowid()</selectKey>
              </insert>
              <select id="ordinary" resultType="int" client="catalog">SELECT MAX(id) FROM items</select>
            </mapper>
            XML);
        $mapper = $this->mapper($mapping);
        self::assertSame(1, $mapper->byRow(7));
        self::assertSame(2, $mapper->bySession(7));
        self::assertSame(99, $mapper->ordinary(7));
        self::assertSame(['insert', 'select', 'insert', 'select'], array_column($this->calls, 0));
    }

    public function testFilterOnlyBindingsFollowTheKeyDialect(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\KeyVariants" globalFilter="enabled = #{visible} --2 + #{extra}">
              <insert id="save" client="catalog">INSERT INTO items (code) VALUES (#{code})
                <selectKey resultType="int">
                  SELECT MIN(i.id) AS k FROM items i WHERE i.code = #{code} GROUP BY i.code ORDER BY k LIMIT 1
                </selectKey>
              </insert>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $mapping = $compiler->compileXml($xml);
        $auto = $mapping->dml('save')->sql->selectKey;
        foreach (SqlDialect::cases() as $dialect) {
            $fixed = $compiler->compileXml($xml, dialect: $dialect)->dml('save')->sql->selectKey;
            $mysql = $dialect->lexerMode() === 'mysql';
            self::assertEquals($fixed->primary, $auto->forDialect($dialect));
            self::assertSame($mysql ? ['code', 'visible', 'extra'] : ['code', 'visible'], array_keys($fixed->primary->bindings));
            $sql = 'SELECT MIN(i.id) AS k FROM items i WHERE i.code = :code AND enabled = :visible'
                . ($mysql ? " --2 + :extra\n" : ' ') . 'GROUP BY i.code ORDER BY k LIMIT 1';
            self::assertSame($sql, $fixed->primary->sql);
        }
        $this->db->insert("INSERT INTO items (code, enabled) VALUES ('same', 0)");
        self::assertSame(2, $this->mapper($mapping)->save('same', 1, 5));
        self::assertSame(['code' => 'same', 'visible' => 1], $this->calls[1][2]);
    }

    public function testExplicitConditionsCannotReplacePolicyChecksOrDuplicateBindings(): void
    {
        $this->db->insert("INSERT INTO items (code, org_id) VALUES ('same', 8)");
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\RepeatedKeyInputs" tenantColumn="org_id" tenantParam="tenant"
                    globalFilter="enabled = #{active}">
              <insert id="save" client="catalog">
                INSERT INTO items (code, enabled) VALUES ('same', #{active})
                <selectKey resultType="int">
                  SELECT COUNT(*) FROM items WHERE org_id = #{tenant} OR enabled = #{active}
                </selectKey>
              </insert>
            </mapper>
            XML);
        self::assertSame(1, $this->mapper($mapping)->save(active: 1, tenant: 7));
        self::assertSame(['select', 'SELECT COUNT(*) FROM items WHERE (org_id = :tenant OR enabled = :active)'
            . ' AND org_id = :tenant AND enabled = :active', ['tenant' => 7, 'active' => 1]], $this->calls[1]);
    }

    public function testUnscopedKeyKeepsTextSubstitution(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\UnrestrictedKey" textSubstitution="identifier">
              <insert id="save" client="catalog">INSERT INTO items (code) VALUES (#{code})
                <selectKey resultType="int">SELECT ${field} FROM items WHERE code = #{code}</selectKey>
              </insert>
            </mapper>
            XML);
        $mapper = $this->mapper($mapping);
        self::assertSame(1, $mapper->save('same', 'id'));
        self::assertSame(['select', 'SELECT id FROM items WHERE code = :code', ['code' => 'same']], $this->calls[1]);
    }

    public function testDisablingTheOnlyPolicyKeepsRawSubstitution(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\KeyRaw" tenantColumn="org_id" tenantParam="tenant">
              <insert id="save" client="catalog" applyTenantScope="false" textSubstitution="raw">
                INSERT INTO items (code) VALUES (#{code})
                <selectKey resultType="int">SELECT ${expression} FROM items WHERE code = #{code}</selectKey>
              </insert>
            </mapper>
            XML);
        self::assertSame(1, $this->mapper($mapping)->save('same', 'MAX(id)'));
        self::assertSame(['select', 'SELECT MAX(id) FROM items WHERE code = :code', ['code' => 'same']], $this->calls[1]);
    }

    public static function unsupportedKeys(): iterable
    {
        yield 'unknown function' => ['SELECT custom_id()'];
        yield 'function argument' => ['SELECT LAST_INSERT_ID(42)'];
        yield 'sequence from query' => ['SELECT currval((SELECT code FROM items))', 'none', SqlDialect::PgSql];
        yield 'variable sequence' => ['SELECT currval(#{sequence})', 'none', SqlDialect::PgSql];
        yield 'pg function on sqlite' => ["SELECT currval('items_id_seq')", 'none', SqlDialect::Sqlite];
        yield 'extra expression' => ['SELECT last_insert_rowid(), (SELECT id FROM items)'];
        yield 'scalar subquery' => ['SELECT (SELECT id FROM items LIMIT 1)'];
        yield 'nested projection' => ['SELECT (SELECT id FROM items LIMIT 1) FROM items'];
        yield 'nested predicate' => ['SELECT id FROM items WHERE code IN (SELECT code FROM items)'];
        yield 'implicit SQLite subquery' => ['SELECT id FROM items WHERE id IN other'];
        yield 'nested order' => ['SELECT id FROM items ORDER BY (SELECT id FROM items)'];
        yield 'derived table' => ['SELECT id FROM (SELECT * FROM items) AS t'];
        yield 'table function' => ['SELECT id FROM item_rows()'];
        yield 'wrong column qualifier' => ['SELECT a.id FROM items b'];
        yield 'wrong predicate qualifier' => ['SELECT id FROM items b WHERE a.enabled = 1'];
        yield 'missing alias' => ['SELECT id FROM items AS'];
        yield 'join' => ['SELECT a.id FROM items a JOIN others b ON a.code = b.code'];
        yield 'second table' => ['SELECT a.id FROM items a, items b'];
        yield 'set operator' => ['SELECT id FROM items UNION SELECT id FROM other'];
        yield 'cte' => ['WITH x AS (SELECT id FROM items) SELECT id FROM x'];
        yield 'multiple statements' => ['SELECT id FROM items; SELECT id FROM items'];
        yield 'executable comment' => ['SELECT id FROM items /*! WHERE code IS NULL */'];
        yield 'unknown call in predicate' => ['SELECT id FROM items WHERE check_id(id)'];
        yield 'variable identifier' => ['SELECT id FROM ${table}', 'identifier'];
        yield 'variable condition' => ['SELECT id FROM items WHERE ${predicate}', 'raw'];
        yield 'wrong fixed mysql' => ['SELECT last_insert_rowid()', 'none', SqlDialect::MySql];
        yield 'wrong fixed sqlite' => ['SELECT LAST_INSERT_ID()', 'none', SqlDialect::Sqlite];
        yield 'wrong fixed pg' => ['SELECT LAST_INSERT_ID()', 'none', SqlDialect::PgSql];
    }

    /** @dataProvider unsupportedKeys */
    public function testUnprovenScopeIsRejectedBeforeGeneration(
        string $query, string $mode = 'none', ?SqlDialect $target = null,
    ): void {
        $xml = <<<XML
            <mapper namespace="Test\\Generated\\RejectedKey" globalFilter="enabled = 1">
              <insert id="save" textSubstitution="{$mode}">
                INSERT INTO items (code) VALUES ('same')
                <selectKey>{$query}</selectKey>
              </insert>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml, dialect: $target);
        foreach (['validateDraft', 'compileDraft'] as $method) {
            try {
                $compiler->$method($draft);
                self::fail('Accepted an unsupported key query');
            } catch (MappingException $error) {
                self::assertSame('save', $error->statementId);
                self::assertSame(2, $error->xmlLine);
                self::assertStringContainsString("selectKey for insert 'save'", $error->description);
                self::assertStringContainsString('keyFromParam', $error->description);
            }
        }
    }

    public function testPolicyColumnsMustReferToTheKeySource(): void
    {
        foreach (['i.org_id', 'i.enabled', 'i.deleted_at'] as $column) {
            try {
                (new MappingCompiler())->compileXml(str_replace($column, 'other.' . substr($column, 2), self::WRITE));
                self::fail("Accepted an unrelated qualifier on {$column}");
            } catch (MappingException $error) {
                self::assertSame('save', $error->statementId);
                self::assertStringContainsString("selectKey for insert 'save': Qualifier 'OTHER'", $error->description);
            }
        }
    }

    public function testGlobalFilterCannotMoveTheSoftDeleteConditionOutsideWhere(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("selectKey for insert 'save': Expected a single globalFilter predicate");
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\InvalidKeyFilter" globalFilter="enabled = 1 ORDER BY id"
                    softDeleteColumn="deleted_at">
              <insert id="save">INSERT INTO items (code) VALUES ('same')
                <selectKey>SELECT id FROM items</selectKey>
              </insert>
            </mapper>
            XML);
    }

    public static function unavailableInputs(): iterable
    {
        yield 'missing argument' => [<<<'XML'
            <mapper namespace="Test\Generated\MissingFilter" interface="Test\Integration\SelectKeyScope\WithoutFilter"
                    globalFilter="enabled = #{visible}">
              <insert id="save">INSERT INTO items (code) VALUES (#{code})
                <selectKey>SELECT id FROM items WHERE code = #{code}</selectKey>
              </insert>
            </mapper>
            XML, 'visible'];
        yield 'local bind' => [<<<'XML'
            <mapper namespace="Test\Generated\LocalFilter" globalFilter="enabled = #{visible}">
              <insert id="save"><bind name="visible" value="1"/>INSERT INTO items (code) VALUES (#{code})
                <selectKey>SELECT id FROM items WHERE code = #{code}</selectKey>
              </insert>
            </mapper>
            XML, 'visible'];
        yield 'unmapped graph input' => [str_replace('<result property="enabled" column="enabled"/>', '', self::GRAPH), 'enabled'];
        yield 'missing property' => [str_replace('i.enabled = 2', 'i.enabled = #{item.missing}', self::WRITE), 'missing'];
    }

    /** @dataProvider unavailableInputs */
    public function testMissingFilterValuesStopCompilation(string $xml, string $input): void
    {
        try {
            (new MappingCompiler())->compileXml($xml);
            self::fail('A filter with an unresolved source reached generation');
        } catch (MappingException $error) {
            self::assertSame('save', $error->statementId);
            self::assertStringContainsString('selectKey', $error->description);
            self::assertStringContainsString($input, $error->description);
        }
    }
}
