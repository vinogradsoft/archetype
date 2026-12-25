<?php
declare(strict_types=1);

namespace Test\Integration\ScopedCache;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Document
{
    public int $id;
    public string $title;
    public int $owner;
    public int $creator;
    public int $editor;
}

interface Documents
{
    public function find(int $id, int $tenant): Document;
    public function visible(int $tenant, PolicyScopeProvider $scope, ?int $after, string $order): array;
    public function save(Document $doc, array $fields, int $tenant, int $actor): void;
}

/** @group security */
final class CodegenQueryCacheScopeTest extends TestCase
{
    private const string VISIBLE_SQL = 'SELECT title FROM docs WHERE id > :after AND org = :tenant AND created_by = :author ORDER BY id ASC';
    private const array FIRST_READ = [self::VISIBLE_SQL, ['after' => 0, 'tenant' => 7, 'author' => 11]];

    private PdoClient $db;
    private SessionContext $session;
    private StatisticsCacheLogger $log;
    private array $calls = [];

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\ScopedCache" interface="Test\Integration\ScopedCache\Documents"
                    tenantColumn="org" tenantParam="tenant" auditActorParam="actor"
                    auditCreatedByColumn="created_by" auditUpdatedByColumn="updated_by">
              <resultMap id="Doc" type="Test\Integration\ScopedCache\Document" update="save">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <result property="owner" column="ORG"/>
                <result property="creator" column="CREATED_BY"/>
                <result property="editor" column="UPDATED_BY"/>
              </resultMap>
              <select id="find" resultMap="Doc" cacheTtl="60" cacheRegion="docs">
                SELECT id, title, org AS ORG, created_by AS CREATED_BY, updated_by AS UPDATED_BY FROM docs WHERE id = #{id}
              </select>
              <select id="visible" resultType="array" policyScopeParam="scope" textSubstitution="raw" cacheTtl="60" cacheRegion="docs">
                SELECT title FROM docs <if test="after != null">WHERE id > #{after}</if> ORDER BY ${order}
              </select>
              <update id="save">
                UPDATE docs <set><if test="fields.title">title = #{doc.title},</if></set> WHERE id = #{doc.id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    public static function stores(): iterable
    {
        yield 'local' => [false];
        yield 'shared' => [true];
    }

    /** @return array{ScopedCacheMapper, ScopedCacheMapper} */
    private function mappers(bool $shared): array
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE docs (id INTEGER, title TEXT, org INT, created_by INT, updated_by INT)');
        $this->db->insert("INSERT INTO docs VALUES (1, 'one', 7, 11, 12), (2, 'two', 7, 21, 22), (1, 'other', 8, 11, 32)");
        $this->db->setLogger(function (string $kind, string $sql, ?array $bind): void {
            $this->calls[] = [$sql, $bind];
        });
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $this->session = new SessionContext(tenant: 7, actor: 13);
        $this->log = new StatisticsCacheLogger();
        $factory = $shared ? new ArrayL2CacheFactory(new RegionsConfiguration()) : null;
        $writer = ScopedCacheRegistry::create($clients, $this->session, $factory, $this->log);
        $reader = $shared ? ScopedCacheRegistry::create($clients, new SessionContext(), $factory, $this->log) : $writer;
        return [$writer, $reader];
    }

    /** @dataProvider stores */
    public function testOnlyIdenticalFinalSqlAndScopeBindingsShareRows(bool $shared): void
    {
        [$first, $reader] = $this->mappers($shared);
        $a = $this->scope('created_by = :author', [':author' => 11]);
        $b = $this->scope('created_by = :author', [':author' => 21]);
        $read = static fn(PolicyScopeProvider $scope) => $reader->visible(7, $scope, 0, 'id ASC');
        self::assertSame([['title' => 'one']], $first->visible(7, $a, 0, 'id ASC'));
        self::assertSame([['title' => 'two']], $read($b));
        self::assertSame([['title' => 'one']], $read($a));
        self::assertSame([self::FIRST_READ, [self::VISIBLE_SQL, ['after' => 0, 'tenant' => 7, 'author' => 21]]], $this->calls);
        self::assertSame(1, $this->log->summary()['hits']);
        self::assertSame(2, $this->log->summary()['misses']);
        self::assertSame(2, $this->log->summary()['puts']);

        $this->calls = [];
        self::assertSame([], $read($this->scope('updated_by = :author', ['author' => 11])));
        self::assertSame([['title' => 'other']], $reader->visible(8, $a, 0, 'id ASC'));
        self::assertSame([['title' => 'other']], $reader->visible(8, $a, null, 'id ASC'));
        self::assertSame([
            [str_replace('created_by', 'updated_by', self::VISIBLE_SQL), self::FIRST_READ[1]],
            [self::VISIBLE_SQL, ['after' => 0, 'tenant' => 8, 'author' => 11]],
            ['SELECT title FROM docs WHERE org = :tenant AND created_by = :author ORDER BY id ASC', ['tenant' => 8, 'author' => 11]],
        ], $this->calls);
        self::assertSame([
            'hits' => 1, 'misses' => 5, 'puts' => 5, 'evictions' => 0, 'regionEvictions' => 0,
        ], $this->log->regionSummary('docs'));
    }

    /** @dataProvider stores */
    public function testInvalidRawAndConflictingScopeFailBeforeCacheLookup(bool $shared): void
    {
        [$first, $reader] = $this->mappers($shared);
        $scope = $this->scope('created_by = :author', ['author' => 11]);
        self::assertSame([['title' => 'one']], $first->visible(7, $scope, 0, 'id ASC'));
        $before = $this->log->summary();
        try {
            $reader->visible(7, $scope, 0, ':order');
            self::fail('Expected a raw parameter to be rejected');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('BindableQuery', $error->getMessage());
        }
        try {
            $reader->visible(7, $this->scope('created_by = :tenant', ['tenant' => 21]), 0, 'id ASC');
            self::fail('Accepted a scope that overwrites the tenant binding');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("binding key 'tenant' collides", $error->getMessage());
        }
        self::assertSame([self::FIRST_READ], $this->calls);
        self::assertSame($before, $this->log->summary());
        self::assertSame([['title' => 'one']], $reader->visible(7, $scope, 0, 'id ASC'));
        self::assertSame([self::FIRST_READ], $this->calls);
        self::assertSame(1, $this->log->summary()['hits']);
    }

    /** @dataProvider stores */
    public function testOnlyACommittedGraphWriteInvalidatesScopedRows(bool $shared): void
    {
        [$writer, $reader] = $this->mappers($shared);
        $scope = $this->scope('created_by = :author', ['author' => 11]);
        $read = static fn() => $reader->visible(7, $scope, 0, 'id ASC');
        self::assertSame([['title' => 'one']], $read());
        $original = $reader->find(1, 7);
        $doc = $writer->find(1, 7);
        self::assertSame(!$shared, $original === $doc);
        self::assertSame(1, $this->log->summary()['hits']);
        self::assertSame([self::FIRST_READ, [
            'SELECT id, title, org AS ORG, created_by AS CREATED_BY, updated_by AS UPDATED_BY FROM docs WHERE id = :id AND org = :tenant',
            ['id' => 1, 'tenant' => 7],
        ]], $this->calls);
        self::assertSame(['title' => true], $writer->updateFieldsAllowlist($doc));
        $snapshot = $this->session->snapshotMap->get(Document::class, '1');
        self::assertSame($writer->snapshotEntity($doc), $snapshot);
        $tx = $this->db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([Document::class => $writer], $this->session), $tx);
        $before = $this->log->summary();
        $this->calls = [];
        try {
            $work->markDirty($doc, ['creator']);
            self::fail('Accepted a protected field');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Unknown update fields', $error->getMessage());
        }
        $doc->owner = 8;
        try {
            $writer->updateGraph($doc, ['title' => true]);
            self::fail('Accepted an owner outside the current tenant');
        } catch (\LogicException $error) {
            self::assertStringContainsString('tenant', $error->getMessage());
        }
        $doc->owner = 7;
        self::assertSame(0, $work->pendingCount());
        self::assertSame(['one', 7, 11, 12], [$doc->title, $doc->owner, $doc->creator, $doc->editor]);
        self::assertSame($snapshot, $this->session->snapshotMap->get(Document::class, '1'));
        self::assertSame([], $this->calls);
        self::assertSame($before, $this->log->summary());

        $doc->title = 'edited';
        $tx->beginTransaction();
        $writer->updateGraph($doc, ['title' => true]);
        self::assertSame([['title' => 'edited']], $read());
        $tx->rollBack();
        self::assertSame($before, $this->log->summary());
        self::assertSame([7, 11, 12], [$doc->owner, $doc->creator, $doc->editor]);
        self::assertSame($snapshot, $this->session->snapshotMap->get(Document::class, '1'));
        self::assertSame($doc, $this->session->identityMap->get(Document::class, '1'));
        self::assertSame([['title' => 'one']], $read());
        self::assertSame(2, $this->log->summary()['hits']);
        $work->markDirty($doc, ['title']);
        $work->flush();
        $work->flush();
        self::assertSame(1, $this->log->summary()['regionEvictions']);
        self::assertSame([['title' => 'edited']], $read());
        self::assertSame([['title' => 'edited']], $read());
        $write = [
            'UPDATE docs SET title = :doc__title, updated_by = :actor WHERE id = :doc__id AND org = :tenant',
            ['doc__title' => 'edited', 'doc__id' => 1, 'actor' => 13, 'tenant' => 7],
        ];
        self::assertSame([$write, self::FIRST_READ, $write, self::FIRST_READ], $this->calls);
        self::assertSame([
            'hits' => 3, 'misses' => 3, 'puts' => 3, 'evictions' => 0, 'regionEvictions' => 1,
        ], $this->log->regionSummary('docs'));
        self::assertSame([11, 13], [$doc->creator, $doc->editor]);
        self::assertSame($doc, $this->session->identityMap->get(Document::class, '1'));
        self::assertSame($writer->snapshotEntity($doc), $this->session->snapshotMap->get(Document::class, '1'));
    }

    private function scope(string $where, array $bind): PolicyScopeProvider
    {
        $scope = $this->createStub(PolicyScopeProvider::class);
        $scope->method('providePolicyScope')->willReturn(new SqlPolicyScope($where, $bind));
        return $scope;
    }
}
