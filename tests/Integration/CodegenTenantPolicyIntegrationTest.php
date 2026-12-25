<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\StatementSql;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Delete;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenTenantPolicyIntegrationTest extends TestCase
{
    public static function windowTargets(): iterable
    {
        yield 'auto' => [null];
        yield 'fixed' => [SqlDialect::Sqlite];
    }

    /**
     * @group security
     * @dataProvider windowTargets
     */
    public function testWindowWordsKeepStaticAndDynamicPoliciesInsideTheStatement(?SqlDialect $dialect): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\WindowPolicyTARGET" tenantColumn="tenant_id" tenantParam="org"
                    globalFilter="enabled = #{flag}" softDeleteColumn="deleted_at">
              <select id="total" resultType="array">
                SELECT SUM(n) AS total FROM metrics AS over HAVING COUNT(*) > 0 LIMIT 1
              </select>
              <select id="conditional" resultType="array">
                SELECT SUM(n) AS total FROM metrics AS over <if test="bounded">HAVING COUNT(*) > 0 LIMIT 1</if>
              </select>
              <select id="allRows" resultType="array" applyTenantScope="false" applyGlobalFilter="false" softDelete="false">
                SELECT SUM(n) AS total FROM metrics AS over HAVING COUNT(*) > 0 LIMIT 1
              </select>
              <update id="copy">UPDATE metrics SET n = over RETURNING id</update>
              <update id="change">UPDATE metrics SET n = #{delta} + over <if test="ids">RETURNING id</if></update>
            </mapper>
            XML;
        $mapping = (new MappingCompiler())->compileXml(str_replace('TARGET', $dialect?->value ?? 'Auto', $xml), dialect: $dialect);
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE metrics (id INT, n INT, over INT, tenant_id INT, enabled INT, deleted_at INT)');
        $db->insert('INSERT INTO metrics VALUES (1, 2, 7, 1, 1, NULL), (2, 8, 9, 2, 1, NULL),'
            . ' (3, 5, 4, 1, 0, NULL), (4, 6, 3, 1, 1, 1)');
        $head = 'SELECT SUM(n) AS total FROM metrics AS over';
        $tail = ' HAVING COUNT(*) > 0 LIMIT 1';
        $filtered = $head . ' WHERE tenant_id = :org AND enabled = :flag AND deleted_at IS NULL';
        $expected = $db->select($filtered . $tail, ['org' => 1, 'flag' => 1]);
        self::assertSame([['total' => 2]], $expected);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $access = new ($mapping->symbols->dataAccess)($clients);
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });

        self::assertSame([['total' => 21]], $access->allRows());
        self::assertSame($expected, $access->total(org: 1, flag: 1));
        self::assertSame($expected, $access->conditional(bounded: true, org: 1, flag: 1));
        self::assertSame($expected, $access->conditional(bounded: false, org: 1, flag: 1));
        self::assertSame([$head . $tail, $filtered . $tail, $filtered . $tail, $filtered], array_column($calls, 0));
        for ($i = 1; $i <= 3; ++$i) {
            self::assertEquals(['flag' => 1, 'org' => 1], $calls[$i][1]);
        }
        self::assertNull($mapping->statement('total')->sql->primary->deferred);
        self::assertNotNull($mapping->statement('conditional')->sql->primary->deferred);
        $access->copy(org: 1);
        $access->change(delta: 2, org: 2, ids: true);
        self::assertSame(['UPDATE metrics SET n = over WHERE tenant_id = :org RETURNING id', ['org' => 1]], $calls[4]);
        self::assertSame(['UPDATE metrics SET n = :delta + over WHERE tenant_id = :org RETURNING id',
            ['delta' => 2, 'org' => 2]], $calls[5]);
        self::assertCount(6, $calls);
        self::assertSame([7, 11, 4, 3], array_column($db->select('SELECT n FROM metrics ORDER BY id'), 'n'));
    }

    /**
     * @group security
     * @dataProvider executableComments
     */
    public function testEveryApplicableDialectChecksTheOriginalPredicate(
        string $query,
        ?SqlDialect $target,
    ): void {
        $xml = <<<XML
<mapper namespace="Test\\Generated\\ExecutableScope" tenantColumn="tenant_id" tenantParam="tenant">
  {$query}
</mapper>
XML;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('ambiguous mysql SQL');
        (new MappingCompiler())->compileXml($xml, dialect: $target);
    }

    public static function executableComments(): iterable
    {
        foreach (['/*! OR id = 2 */', '/*M! OR id = 2 */'] as $comment) {
            foreach ([null, SqlDialect::MySql, SqlDialect::MariaDb] as $target) {
                $name = ($target?->value ?? 'auto') . ' ' . $comment;
                yield "read $name" => [
                    '<select id="read" resultType="array">SELECT id FROM samples WHERE id = #{id} ' . $comment . '</select>', $target,
                ];
                yield "write $name" => [
                    '<update id="write">UPDATE samples SET n = #{value} WHERE id = #{id} ' . $comment . '</update>', $target,
                ];
                yield "filter $name" => [
                    '<select id="read" resultType="array" globalFilter="id = 1 ' . $comment . '">SELECT id FROM samples</select>', $target,
                ];
                yield "filter after visible OR $name" => [
                    '<select id="read" resultType="array" globalFilter="id = 1 OR id = 2 ' . $comment . '">SELECT id FROM samples</select>', $target,
                ];
                yield "only filter $name" => [
                    '<select id="read" resultType="array" applyTenantScope="false" globalFilter="id = 1 ' . $comment
                    . '">SELECT id FROM samples</select>', $target,
                ];
            }
        }
    }

    public function testConditionalCommentRequiresKnownSyntaxOnlyWhenIncluded(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ConditionalComment" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" resultType="array">
    SELECT id FROM samples WHERE id = #{id}<if test="note"> /*M! OR id = 2 */</if>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('select')
            ->with('SELECT id FROM samples WHERE id = :id AND tenant_id = :tenant', ['id' => 1, 'tenant' => 2])
            ->willReturn([]);
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);
        $access = new $mapping->symbols->dataAccess($registry);
        self::assertSame([], $access->read(id: 1, tenant: 2, note: false));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('ambiguous portable SQL');
        $access->read(id: 1, tenant: 2, note: true);
    }

    public function testQuotedCommentMarkersDoNotRequireDialectSelection(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\QuotedPolicy" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" resultType="array">
    SELECT id FROM samples WHERE label = '/*! OR id = 2 */' OR label = '/*M! OR id = 3 */'
  </select>
  <select id="filtered" resultType="array" globalFilter="label = '/*! OR id = 2 */'">
    SELECT id FROM samples <if test="ordered">ORDER BY id</if>
  </select>
</mapper>
XML);
        $plan = $mapping->statement('read')->sql;
        self::assertSame([], $plan->alternatives);
        self::assertFalse($mapping->statement('filtered')->sql->useClientSyntax);
        self::assertSame([], $mapping->statement('filtered')->sql->alternatives);
        self::assertSame("SELECT id FROM samples WHERE (label = '/*! OR id = 2 */' OR label = '/*M! OR id = 3 */')"
            . ' AND tenant_id = :tenant', $plan->primary->sql);
    }

    public function testFixedPostgresAndSqliteTreatTheSameFilterAsPlainComment(): void
    {
        foreach ([SqlDialect::PgSql, SqlDialect::Sqlite] as $target) {
            $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\PlainComments" globalFilter="active = 1 /*! OR id = 2 */">
  <select id="read" resultType="array">SELECT id FROM samples WHERE id = #{id}</select>
</mapper>
XML, dialect: $target);
            $plan = $mapping->statement('read')->sql;
            self::assertFalse($plan->useClientSyntax);
            self::assertSame('SELECT id FROM samples WHERE id = :id AND active = 1 /*! OR id = 2 */', $plan->primary->sql);
        }
    }

    public function testOffsetColumnAndPaginationWithATenantFilter(): void
    {
        $clients = new ClientRegistry();
        $calls = [];
        $db = new PdoClient(new SqliteAccess([]), static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $clients->register('default', static fn() => $db);
        $db->update('CREATE TABLE samples ("offset" INTEGER, tenant_id INTEGER)');
        $db->update('INSERT INTO samples VALUES (8, 2), (11, 3)');
        foreach ([null, SqlDialect::Sqlite] as $target) {
            $name = $target === null ? 'AutoSamples' : 'SqliteSamples';
            $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" resultType="array">SELECT s.offset FROM samples s</select>
  <select id="page" resultType="array">SELECT s.offset FROM samples s ORDER BY s.offset LIMIT 1 OFFSET 0</select>
  <select id="either" resultType="array">SELECT s.offset FROM samples s WHERE s.offset = 8 OR s.offset = 11 ORDER BY s.offset</select>
  <select id="unqualified" resultType="array">SELECT tenant_id, offset FROM samples WHERE offset > 3</select>
  <select id="quoted" resultType="array">SELECT s. /* label */ [offset] FROM samples s</select>
  <select id="find" resultType="array">SELECT s.offset FROM samples s
    <if test="threshold != null">WHERE s.offset &gt; #{threshold}</if>
  </select>
</mapper>
XML, SamplesRepository::class, dialect: $target);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $samples = $mapping->symbols->registry::create($clients, new SessionContext());
            $sql = 'SELECT s.offset FROM samples s WHERE tenant_id = :tenant';
            self::assertSame($sql, StatementSql::staticSql($mapping->statement('read')->sql, 'read', SqlDialect::Sqlite));
            foreach ([2 => [8], 3 => [11], 4 => []] as $tenant => $expected) {
                $reference = $db->select($sql, ['tenant' => $tenant]);
                self::assertSame($expected, array_column($reference, 'offset'));
                self::assertSame($reference, $samples->read($tenant));
                self::assertSame([$sql, ['tenant' => $tenant]], end($calls));
                foreach (['page', 'either', 'unqualified', 'quoted'] as $method) {
                    self::assertSame($expected, array_column($samples->$method($tenant), 'offset'));
                }
            }
            $calls = [];
            foreach ([[2, null, [8]], [2, 5, [8]], [2, 9, []], [3, null, [11]]] as [$tenant, $threshold, $expected]) {
                self::assertSame($expected, array_column($samples->find($tenant, $threshold), 'offset'));
                self::assertSame($threshold === null
                    ? [$sql, ['tenant' => $tenant]]
                    : ['SELECT s.offset FROM samples s WHERE s.offset > :threshold AND tenant_id = :tenant',
                        ['threshold' => $threshold, 'tenant' => $tenant]], end($calls));
            }
            self::assertCount(4, $calls);
        }
    }

    public function testInvalidRuntimeBoundaryStopsBeforeTheClient(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\UnsafeScope" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" textSubstitution="raw" resultType="array">SELECT id FROM samples ${suffix}</select>
</mapper>
XML, dialect: SqlDialect::MySql);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('select');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $access = new $mapping->symbols->dataAccess($clients);
        foreach (['WHERE (active', '/* open', '/*! WHERE active */', 'WHERE hidden = 1)',
            'WHERE id = 1 /*! OR id = 2 */', 'WHERE id = 1 /*M! OR id = 2 */'] as $suffix) {
            try {
                $access->read(tenant: 2, suffix: $suffix);
                self::fail('Expected a composition error');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('WHERE', $error->getMessage());
            }
        }
    }

    private function textPolicy(ClientRegistry $clients): object
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\TextPolicy" tenantColumn="tenant_id" tenantParam="owner">
  <select id="byCondition" textSubstitution="raw" resultType="array">
    SELECT id FROM posts WHERE ${condition} ORDER BY id
  </select>
  <update id="rename" textSubstitution="raw">UPDATE posts SET title = #{title} WHERE ${condition}</update>
  <insert id="add" textSubstitution="identifier">
    INSERT INTO posts (id, ${column}) VALUES (#{id}, #{value})
  </insert>
  <insert id="optional">
    INSERT INTO posts (id <if test="extra != null">, tenant_id</if>)
    VALUES (#{id} <if test="extra != null">, #{extra}</if>)
  </insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $clients->get('default')->update('CREATE TABLE posts (id INTEGER, title TEXT, tenant_id INTEGER)');
        return \Test\Generated\TextPolicy\TextPolicyRegistry::create($clients, new SessionContext());
    }

    public function testTenantPredicateIsAppliedAfterTextSubstitution(): void
    {
        $clients = new ClientRegistry();
        $posts = $this->textPolicy($clients);
        $posts->add(id: 1, column: 'title', value: 'A', owner: 8);
        $posts->add(id: 2, column: 'title', value: 'B', owner: 5);
        $condition = \Archetype\Query\Query::raw('id = ? OR id = ?', [1, 2]);
        self::assertSame([['id' => 2]], $posts->byCondition(condition: $condition, owner: 5));
        $posts->rename(condition: $condition, title: 'C', owner: 5);
        self::assertSame(['A', 'C'], array_column($clients->get('default')->select('SELECT title FROM posts ORDER BY id'), 'title'));
    }

    public function testDynamicInsertRejectsExplicitPolicyColumnsBeforeWriting(): void
    {
        $clients = new ClientRegistry();
        $posts = $this->textPolicy($clients);
        $posts->optional(id: 1, extra: null, owner: 5);
        foreach ([
            fn() => $posts->add(id: 2, column: 'tenant_id', value: 8, owner: 5),
            fn() => $posts->optional(id: 3, extra: 8, owner: 5),
        ] as $insert) {
            try {
                $insert();
                self::fail('Duplicate policy target was accepted');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('tenant_id', $error->getMessage());
            }
        }
        self::assertSame([['id' => 1, 'tenant_id' => 5]], $clients->get('default')->select('SELECT id, tenant_id FROM posts'));
    }

    public function testExplicitAuditColumnIsRejectedWhenCompilingStaticSql(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('created_at');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\DuplicateColumn" auditCreatedAtColumn="created_at">
  <insert id="add">INSERT INTO posts (id, "created_at") VALUES (#{id}, NULL)</insert>
</mapper>
XML);
        (new StubGenerator())->generate($mapping);
    }

    public function testPolicyParametersCannotOverwriteObjectFields(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\PolicyKeys" tenantColumn="tenant_id" tenantParam="post__id"
        auditCreatedByColumn="author_id" auditActorParam="post__author">
  <insert id="add">INSERT INTO posts (id, label) VALUES (#{post.id}, #{post.author})</insert>
  <insert id="batch" bulkParam="post">INSERT INTO posts (id, label) VALUES (#{post.id}, #{post.author})</insert>
  <select id="find" resultType="array">
    SELECT id FROM posts WHERE id = #{post.id}
  </select>
  <select id="dynamic" resultType="array">
    SELECT id FROM posts <where><if test="post.id != null">id = #{post.id}</if></where>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE posts (id INTEGER, label TEXT, tenant_id INTEGER, author_id INTEGER)');
        $posts = \Test\Generated\PolicyKeys\PolicyKeysRegistry::create($clients, new SessionContext());
        $posts->add(post: (object)['id' => 7, 'author' => 'A'], post__id: 5, post__author: 11);
        $posts->batch(post: [['id' => 8, 'author' => 'B']], post__id: 5, post__author: 12);
        self::assertSame([
            ['id' => 7, 'label' => 'A', 'tenant_id' => 5, 'author_id' => 11],
            ['id' => 8, 'label' => 'B', 'tenant_id' => 5, 'author_id' => 12],
        ], $db->select('SELECT * FROM posts ORDER BY id'));
        foreach (['find', 'dynamic'] as $method) {
            self::assertSame([['id' => 7]], $posts->{$method}(post: (object)['id' => 7], post__id: 5));
            self::assertSame([], $posts->{$method}(post: (object)['id' => 7], post__id: 6));
        }
    }

    public function testHybridStatementsInheritTheXmlPolicies(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\HybridPolicy" tenantColumn="posts.tenant_id" tenantParam="tenantId"
        globalFilter="kind = #{kind}" softDeleteColumn="deleted_at"
        auditCreatedByColumn="posts.created_by" auditUpdatedByColumn="posts.updated_by" auditActorParam="actor"/>
XML, HybridPolicyMethods::class, hybrid: new Mapper('Test\Generated\HybridPolicy'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, kind TEXT, deleted_at INT, created_by INT, updated_by INT)');
        $db->update("INSERT INTO posts (id, tenant_id, kind, deleted_at) VALUES (1, 5, 'blog', NULL), (2, 6, 'blog', NULL), (3, 5, 'blog', 1), (4, 5, 'news', NULL)");
        $posts = new \Test\Generated\HybridPolicy\HybridPolicyRepository(
            \Test\Generated\HybridPolicy\HybridPolicyRegistry::create($clients, new SessionContext())
        );
        self::assertSame([1], array_column($posts->find(5, 'blog', null), 'id'));
        self::assertSame([], $posts->find(5, 'blog', 2));
        $posts->create(5, 17, 5);
        self::assertSame(0, $posts->change(6, 18, 5));
        self::assertSame(1, $posts->change(5, 19, 5));
        self::assertSame([['tenant_id' => 5, 'created_by' => 17, 'updated_by' => 19]],
            $db->select('SELECT tenant_id, created_by, updated_by FROM posts WHERE id = 5'));
        self::assertSame(0, $posts->remove(6, 5));
        self::assertSame(1, $posts->remove(5, 5));
    }

    public function testPoliciesProvideArgumentsWhenThereIsNoInterface(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ImplicitPolicy" tenantColumn="tenant_id" tenantParam="tenantId"
        softDeleteColumn="deleted_at" auditCreatedByColumn="created_by" auditActorParam="actor">
  <insert id="add">INSERT INTO posts (id) VALUES (#{id})</insert>
  <select id="find" resultType="array" withDeletedParam="includeDeleted">SELECT id FROM posts ORDER BY id</select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, tenant_id INT NOT NULL, created_by INT NOT NULL, deleted_at INT)');
        $posts = \Test\Generated\ImplicitPolicy\ImplicitPolicyRegistry::create($clients, new SessionContext());
        $posts->add(id: 1, tenantId: 5, actor: 10);
        $posts->add(id: 2, tenantId: 6, actor: 14);
        $db->update('UPDATE posts SET deleted_at = 1 WHERE id = 1');
        self::assertSame([], $posts->find(tenantId: 5, includeDeleted: false));
        self::assertSame([['id' => 1]], $posts->find(tenantId: 5, includeDeleted: true));
        self::assertSame([['created_by' => 10]], $db->select('SELECT created_by FROM posts WHERE id = 1'));
    }

    public function testConflictingPolicyTargetsAreRejectedAtParseTime(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Duplicate policy column 'tenant_id'");
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Conflict" tenantColumn="tenant_id" tenantParam="owner"
        auditCreatedByColumn="posts.tenant_id" auditActorParam="actor">
  <insert id="create">INSERT INTO posts (id) VALUES (#{id})</insert>
</mapper>
XML);
    }

    public function testTenantPolicyIsGeneratedForCrudAndCanBeDisabledPerStatement(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-tenant-policy.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleTenant/ExampleTenantDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        $findUsers = $dataAccess->publicMethod('findUsers');
        $this->assertStringContainsString(
            'SELECT id, email FROM users WHERE tenant_id = :tenantId ORDER BY id',
            $findUsers
        );
        $this->assertStringContainsString("'tenantId' => \$tenantId", $findUsers);

        $findUsersNoTenant = $dataAccess->publicMethod('findUsersNoTenant');
        $this->assertStringNotContainsString('tenant_id = :tenantId', $findUsersNoTenant);
        $this->assertStringNotContainsString("'tenantId' => \$tenantId", $findUsersNoTenant);

        $insertUser = $dataAccess->publicMethod('insertUser');
        $this->assertStringContainsString(
            'INSERT INTO users (id, email, tenant_id) VALUES (:id, :email, :tenantId)',
            $insertUser
        );
        $this->assertStringContainsString("'tenantId' => \$tenantId", $insertUser);

        $renameUser = $dataAccess->publicMethod('renameUser');
        $this->assertStringContainsString(
            'UPDATE users SET email = :email WHERE id = :id AND tenant_id = :tenantId',
            $renameUser
        );
        $this->assertStringContainsString("'tenantId' => \$tenantId", $renameUser);

        $deleteUser = $dataAccess->publicMethod('deleteUser');
        $this->assertStringContainsString(
            'DELETE FROM users WHERE id = :id AND tenant_id = :tenantId',
            $deleteUser
        );
        $this->assertStringContainsString("'tenantId' => \$tenantId", $deleteUser);
    }
}

interface SamplesRepository
{
    public function read(int $tenant): array;
    public function page(int $tenant): array;
    public function either(int $tenant): array;
    public function unqualified(int $tenant): array;
    public function quoted(int $tenant): array;
    public function find(int $tenant, ?int $threshold): array;
}

interface HybridPolicyMethods
{
    #[Select('SELECT id FROM posts <where><if test="id != null">id = #{id}</if></where> ORDER BY id')]
    public function find(int $tenantId, string $kind, ?int $id): array;

    #[Insert("INSERT INTO posts (id, kind) VALUES (#{id}, 'blog')")]
    public function create(int $tenantId, int $actor, int $id): void;

    #[Update("UPDATE posts SET kind = 'news' WHERE id = #{id}")]
    public function change(int $tenantId, int $actor, int $id): int;

    #[Delete('DELETE FROM posts WHERE id = #{id}')]
    public function remove(int $tenantId, int $id): int;
}
