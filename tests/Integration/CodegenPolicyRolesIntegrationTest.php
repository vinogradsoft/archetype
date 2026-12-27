<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @group security */
final class CodegenPolicyRolesIntegrationTest extends TestCase
{
    private PdoClient $db;
    private array $calls = [];

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
    }

    private function mapper(string $xml): object
    {
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler->validateDraft($draft);
        $mapping = $compiler->compileDraft($draft);
        $generator = new StubGenerator();
        $files = $generator->generate($mapping);
        self::assertSame($generator->generate($compiler->compileXml($xml))->all(), $files->all());
        GeneratedClasses::load($files);
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $this->db->setLogger(function (string $kind, string $sql, ?array $bind): void {
            $this->calls[] = [$kind, $sql, $bind];
        });
        return ($mapping->symbols->registry)::create($clients, new SessionContext(tenant: 99, actor: 98));
    }

    public function testFlagChangesOnlySoftDeletionWithRepeatedFilterInputs(): void
    {
        $this->db->update('CREATE TABLE items (id INT, org INT, active INT, listed INT, deleted_at INT, region INT, public_access INT)');
        $this->db->insert(<<<'SQL'
            INSERT INTO items VALUES
              (1, 7, 1, 1, NULL, 3, 0), (2, 7, 1, 1, NULL, 3, 0), (3, 7, 1, 1, 1, 0, 1),
              (4, 8, 1, 1, NULL, 0, 1), (5, 8, 1, 1, 1, 3, 0),    (6, 7, 0, 1, 1, 0, 1),
              (7, 7, 1, 0, NULL, 3, 0), (8, 7, 1, 1, 1, 0, 0)
            SQL);
        $mapper = $this->mapper(<<<'XML'
            <mapper namespace="Test\Generated\RoleReads" tenantColumn="org" tenantParam="org"
                    globalFilter="active = #{filter.enabled}" softDeleteColumn="deleted_at">
              <select id="history" resultType="array" withDeletedParam="deleted" policyScopeParam="scope"
                      globalFilter="listed = #{filter.enabled} AND id >= #{filter.first}">
                SELECT id FROM items ORDER BY id
              </select>
            </mapper>
            XML);
        $filter = (object)['enabled' => 1, 'first' => 2];
        $scope = $this->createStub(PolicyScopeProvider::class);
        $scope->method('providePolicyScope')->willReturn(new SqlPolicyScope('region = :region OR public_access = 1', ['region' => 3]));
        foreach ([[7, false, [2]], [7, true, [2, 3]], [8, false, [4]], [8, true, [4, 5]]] as [$org, $deleted, $ids]) {
            $rows = $mapper->history(org: $org, filter: $filter, deleted: $deleted, scope: $scope);
            self::assertSame($ids, array_column($rows, 'id'));
            $sql = 'SELECT id FROM items WHERE org = :org AND active = :filter__enabled'
                . ' AND listed = :filter__enabled AND id >= :filter__first'
                . ($deleted ? '' : ' AND deleted_at IS NULL') . ' AND (region = :region OR public_access = 1) ORDER BY id';
            $bindings = ['filter__enabled' => 1, 'filter__first' => 2, 'org' => $org, 'region' => 3];
            self::assertSame([['select', $sql, $bindings]], $this->calls);
            $this->calls = [];
        }
    }

    public function testDirectWritesKeepTenantActorAndKeyFilterSeparate(): void
    {
        $this->db->update('CREATE TABLE items (id INTEGER PRIMARY KEY, org INT, code TEXT, title TEXT,'
            . ' creator INT, editor INT, visible INT DEFAULT 1, UNIQUE (org, code))');
        $this->db->insert("INSERT INTO items (org, code, title, creator, editor) VALUES (8, 'x', 'other', 50, 50)");
        $mapper = $this->mapper(<<<'XML'
            <mapper namespace="Test\Generated\RoleWrites" tenantColumn="org" tenantParam="__tenant"
                    auditCreatedByColumn="creator" auditUpdatedByColumn="editor" auditActorParam="__actor"
                    globalFilter="visible = #{visible}">
              <insert id="add">INSERT INTO items (code, title) VALUES (#{code}, #{title})
                <selectKey resultType="int">SELECT id FROM items WHERE code = #{code}</selectKey>
              </insert>
              <update id="edit">UPDATE items SET title = #{title} WHERE code = #{code}</update>
              <insert id="save" upsert="pg" upsertConflict="org,code" upsertUpdate="title,editor">
                INSERT INTO items (code, title) VALUES (#{code}, #{title})
              </insert>
            </mapper>
            XML);
        $insert = 'INSERT INTO items (code, title, creator, editor, org) VALUES (:code, :title, :p__actor, :p__actor, :p__tenant)';
        self::assertSame(2, $mapper->add(code: 'x', title: 'first', __tenant: 7, __actor: 20, visible: 1));
        self::assertSame([
            ['insert', $insert, ['code' => 'x', 'title' => 'first', 'p__tenant' => 7, 'p__actor' => 20]],
            ['select', 'SELECT id FROM items WHERE code = :code AND org = :p__tenant AND visible = :visible',
                ['code' => 'x', 'visible' => 1, 'p__tenant' => 7]],
        ], $this->calls);
        $this->checkRows('first', 20);

        $mapper->edit(code: 'x', title: 'second', __tenant: 7, __actor: 21);
        self::assertSame([
            ['update', 'UPDATE items SET title = :title, editor = :p__actor WHERE code = :code AND org = :p__tenant',
                ['title' => 'second', 'code' => 'x', 'p__tenant' => 7, 'p__actor' => 21]],
        ], $this->calls);
        $this->checkRows('second', 21);

        $mapper->save(code: 'x', title: 'third', __tenant: 7, __actor: 22);
        self::assertSame([
            ['insert', $insert . ' ON CONFLICT (org, code) DO UPDATE SET title = EXCLUDED.title, editor = EXCLUDED.editor',
                ['code' => 'x', 'title' => 'third', 'p__tenant' => 7, 'p__actor' => 22]],
        ], $this->calls);
        $this->checkRows('third', 22);
    }

    private function checkRows(string $title, int $editor): void
    {
        self::assertSame([
            ['org' => 7, 'title' => $title, 'creator' => 20, 'editor' => $editor],
            ['org' => 8, 'title' => 'other', 'creator' => 50, 'editor' => 50],
        ], $this->db->select('SELECT org, title, creator, editor FROM items ORDER BY org'));
        $this->calls = [];
    }
}
