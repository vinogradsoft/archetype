<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Delete;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

#[Mapper('Test\Generated\GuardAttributes')]
interface GuardedWrites
{
    public const string FILTER = <<<'XML'
<where>
  <choose>
    <when test="ids != null">
      <foreach collection="ids" item="id" open="id IN (" separator="," close=")">
        <if test="id != null">#{id}</if>
      </foreach>
    </when>
    <otherwise>1=0</otherwise>
  </choose>
</where>
XML;

    #[Delete('DELETE FROM entries ' . self::FILTER)]
    public function remove(?array $ids): int;

    #[Update('UPDATE entries SET active=0 ' . self::FILTER)]
    public function disable(?array $ids): int;

    #[Update('UPDATE entries SET active=(SELECT 0 WHERE 1=1) <if test="id != null"><trim prefix="WHERE">id=#{id}</trim></if>')]
    public function disableOne(?int $id): int;
}

final class CodegenDynamicForeachIntegrationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Iteration" interface="Test\Integration\IterationMethods"
        tenantColumn="tenant_id" tenantParam="tenantId">
  <select id="byIds" resultType="array">
    SELECT id FROM entries WHERE id IN
    <foreach collection="ids" item="tenantId" open="(" close=")" separator="," empty="null">
      <if test="tenantId != null">#{tenantId}</if>
    </foreach>
    ORDER BY id
  </select>
  <select id="byPairs" resultType="array">
    SELECT id FROM entries WHERE
    <foreach collection="buckets" item="bucket" separator=" OR " empty="1=0">
      <foreach collection="ids" item="id" separator=" OR " empty="1=0">
        (bucket = #{bucket} AND id = #{id})
      </foreach>
    </foreach>
    ORDER BY id
  </select>
  <select id="filtered" resultType="array">
    SELECT id FROM entries
    <where>
      /* optional label */ <if test="label != null">AND label = #{label}</if>
    </where>
    ORDER BY id
  </select>
  <select id="activeIds" resultType="array">
    SELECT id FROM entries WHERE id IN
    <foreach collection="ids" item="id" open="(" close=")" empty="null" separator=",">
      /* candidate */ <if test="id != null">#{id}</if>
    </foreach>
    ORDER BY id
  </select>
  <update id="rename">
    UPDATE entries
    <set> /* edits */ <if test="label != null">label = #{label},</if> /* end */ </set>
    <trim prefix="WHERE" prefixOverrides="AND|OR">
      /* owner */ AND id = #{id}
    </trim>
  </update>
  <select id="byScope" resultType="array">
    SELECT id FROM entries WHERE
    <foreach collection="ids" item="scope__bucket" separator=" OR " empty="1=0">
      (bucket = #{scope.bucket} AND id = #{scope__bucket})
    </foreach>
    ORDER BY id
  </select>
  <select id="byLabels" resultType="array">
    SELECT id FROM entries WHERE label IN
    <foreach collection="labels" item="name" open="(" close=")" separator="," empty="null">
      <bind name="clean" value="trim(name)"/>
      #{clean}
    </foreach>
    ORDER BY id
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    private function repository(): IterationMethods
    {
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, bucket INTEGER, tenant_id INTEGER, label TEXT)');
        $db->update("INSERT INTO entries VALUES (0, 10, 12, 'z'), (1, 10, 11, 'a'), (2, 10, 3, 'a'), (3, 20, 11, 'b')");
        $mapper = \Test\Generated\Iteration\IterationRegistry::create($clients, new SessionContext());
        return new \Test\Generated\Iteration\IterationRepository($mapper);
    }

    public function testLoopLocalCannotReplaceTheTenantParameter(): void
    {
        $rows = $this->repository()->byIds(11, [null, 1, 2, 3]);
        self::assertSame([1, 3], array_column($rows, 'id'));
    }

    public function testNullCheckKeepsZeroInLoop(): void
    {
        $rows = $this->repository()->byIds(12, [null, 0]);
        self::assertSame([0], array_column($rows, 'id'));
    }

    public function testEmptyWritePredicateCannotRemoveAllRows(): void
    {
        $compiler = new MappingCompiler();
        $filter = GuardedWrites::FILTER;
        $xml = <<<XML
<mapper namespace="Test\Generated\GuardXml" interface="Test\Integration\GuardedWrites">
  <delete id="remove">DELETE FROM entries {$filter}</delete>
  <update id="disable">UPDATE entries SET active=0 {$filter}</update>
  <update id="disableOne">UPDATE entries SET active=(SELECT 0 WHERE 1=1)
    <if test="id != null"><trim prefix="WHERE">id=#{id}</trim></if>
  </update>
</mapper>
XML;
        foreach ([$compiler->compileXml($xml), $compiler->compileAttributes(GuardedWrites::class)] as $mapping) {
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $clients = new ClientRegistry();
            $db = new PdoClient(new SqliteAccess([]));
            $clients->register('default', static fn() => $db);
            $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, active INTEGER)');
            $db->insert('INSERT INTO entries VALUES (0,1),(1,1),(2,1)');
            $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
            $calls = [];
            $db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$calls): void {
                $calls[] = [$sql, $args];
            });
            foreach ([['remove', []], ['disable', []], ['remove', [null]], ['disable', [null, null]], ['disableOne', null]] as [$method, $argument]) {
                try {
                    $mapper->{$method}($argument);
                    self::fail('Empty predicate reached the database');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('WHERE', $error->getMessage());
                }
            }
            self::assertSame([], $calls);
            self::assertSame(0, $mapper->remove(null));
            self::assertSame(['DELETE FROM entries WHERE 1=0', null], $calls[0]);
            self::assertSame(1, $mapper->remove([0]));
            self::assertSame([0], array_values($calls[1][1]));
            self::assertSame([1, 2], array_column($db->select('SELECT id FROM entries WHERE active=1 ORDER BY id'), 'id'));
            self::assertSame(1, $mapper->disableOne(2));
            $calls = [];
            self::assertSame(1, $mapper->disable([null, 1, 42]));
            self::assertCount(1, $calls);
            self::assertSame([1, 42], array_values($calls[0][1]));
            self::assertSame([], $db->select('SELECT id FROM entries WHERE active=1'));
        }
    }

    public function testEmptyListReachesForeachFallbackInsideNullCheck(): void
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-foreach.xml'));
        // Other fixtures generate a different mapper in the same namespace.
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            'namespace="Archetype\Codegen\User\ExampleUser"', 'namespace="Test\Generated\EmptyIds"', $xml,
        ));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, uuid TEXT)');
        $db->insert("INSERT INTO users VALUES (1, 'one', 'a'), (2, 'two', 'b'), (3, 'three', 'c')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = \Test\Generated\EmptyIds\EmptyIdsRegistry::create($clients, new SessionContext());
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [preg_replace('/\s+/', ' ', $sql), $bindings];
        });
        self::assertSame([], $mapper->findByIds([], null));
        self::assertSame([['SELECT id, username, uuid FROM users WHERE id IN (NULL)', null]], $calls);
    }

    public function testBothLoopCountersParticipateInNestedBindings(): void
    {
        $rows = $this->repository()->byPairs(11, [10, 20], [1, 2, 3]);
        self::assertSame([1, 3], array_column($rows, 'id'));
    }

    public function testWhereIgnoresCommentsWhenLookingForTheFirstCondition(): void
    {
        $repo = $this->repository();
        self::assertSame([1, 3], array_column($repo->filtered(11, null), 'id'));
        self::assertSame([3], array_column($repo->filtered(11, 'b'), 'id'));
    }

    public function testCommentOnlyIterationsDoNotCreateListElements(): void
    {
        $repo = $this->repository();
        self::assertSame([1, 3], array_column($repo->activeIds(11, [1, null, 3]), 'id'));
        self::assertSame([], $repo->activeIds(11, [null]));
    }

    public function testCommentsDoNotHideTrailingSetCommaOrTrimPrefix(): void
    {
        $repo = $this->repository();
        self::assertSame(1, $repo->rename(11, 3, 'a'));
        self::assertSame([1, 3], array_column($repo->byLabels(11, ['a']), 'id'));
    }

    public function testLocalItemAndFlattenedPropertyKeepDistinctBindings(): void
    {
        $rows = $this->repository()->byScope(11, new IterationScope(10), [1, 3]);
        self::assertSame([1], array_column($rows, 'id'));
    }

    public function testBindInsideLoopRetainsEveryValue(): void
    {
        $rows = $this->repository()->byLabels(11, ['a ', ' b']);
        self::assertSame([1, 3], array_column($rows, 'id'));
    }

    public function testNestedCollectionAndFallbackUseTheOuterScope(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Groups" interface="Test\Integration\GroupMethods">
  <select id="find" resultType="array">
    SELECT 1 AS matched WHERE
    <foreach collection="groups" index="fallback" item="ids" separator=" AND ">
      #{fallback} IN
      <foreach collection="ids" item="id" open="(" close=")" separator="," empty="(#{fallback})">
        #{id}
      </foreach>
    </foreach>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $query = \Test\Generated\Groups\GroupsRegistry::create($clients, new SessionContext());
        self::assertSame([['matched' => 1]], $query->find([7 => [], 8 => [8, 9], 10 => [10]]));
        self::assertSame([], $query->find([7 => [], 8 => [7]]));
    }

    public function testKeyAndValueMustHaveDistinctLocalNames(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('distinct');
        (new MappingCompiler())->validateXml(<<<'XML'
<mapper namespace="Test\Iteration">
  <select id="find" resultType="array">SELECT <foreach collection="ids" item="id" index="id">#{id}</foreach></select>
</mapper>
XML);
    }

    public static function sqliteTargets(): iterable
    {
        yield 'automatic' => [null, 'Auto'];
        yield 'fixed' => [SqlDialect::Sqlite, 'Fixed'];
    }

    /** @dataProvider sqliteTargets */
    public function testOnlyActiveMarkersAreSplicedIntoTheLoop(?SqlDialect $target, string $name): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\LoopNAME">
  <select id="valuesFor" resultType="array">
    <bind name="delta" value="offset"/>
    <foreach collection="ids" index="pos" item="scope__id" separator=" UNION ALL " empty="error">
      SELECT ':scope__id  #{pos} ''Я''' AS label, #{scope.id} AS outer_id,
             #{scope__id} + #{scope__id} AS twice, #{pos} + #{delta} AS n
             /* :pos :scope.id */ , 1 AS [#{pos}]
    </foreach>
  </select>
  <select id="nested" resultType="array" textSubstitution="raw">
    <foreach collection="queries" item="q" index="id" separator=" UNION ALL ">
      SELECT #{id} AS i, (${q}) AS n, '${q} :id' AS label
    </foreach>
  </select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml(str_replace('NAME', $name, $xml), dialect: $target);
        $output = (new StubGenerator())->generate($mapping);
        GeneratedClasses::load($output);
        $db = new PdoClient(new SqliteAccess([]));
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        self::assertSame([
            ['label' => ":scope__id  #{pos} 'Я'", 'outer_id' => 7, 'twice' => 6, 'n' => 9, '#{pos}' => 1],
            ['label' => ":scope__id  #{pos} 'Я'", 'outer_id' => 7, 'twice' => 8, 'n' => 11, '#{pos}' => 1],
        ], $mapper->valuesFor(ids: [0 => 3, 2 => 4], scope: (object)['id' => 7], offset: 9));
        [$sql, $bindings] = $calls[0];
        self::assertSame([3, 0, 7, 9, 4, 2], array_values($bindings));
        self::assertSame(7, $bindings['scope__id']);
        self::assertSame(2, substr_count($sql, '/* :pos :scope.id */'));
        self::assertSame(2, substr_count($sql, ':scope__id AS outer_id'));
        foreach ([3, 4] as $id) {
            $key = array_search($id, $bindings, true);
            self::assertStringContainsString(":{$key} + :{$key} AS twice", $sql);
        }
        self::assertSame([
            ['i' => 1, 'n' => 8, 'label' => '${q} :id'],
            ['i' => 2, 'n' => 6, 'label' => '${q} :id'],
        ], $mapper->nested([
            1 => new RawExpression('SELECT :id', ['id' => 8]),
            2 => new RawExpression('SELECT :id + 1', ['id' => 5]),
        ]));
        self::assertSame([1, 8, 2, 5], array_values($calls[1][1]));
        self::assertCount(2, $calls);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Empty collection');
        $mapper->valuesFor(ids: [], scope: (object)['id' => 7], offset: 9);
    }

    public function testIncludedConditionBindsTheArgumentItemOrIndexAtEachUse(): void
    {
        $condition = '<if test="item != null"> + #{item}</if>';
        $loop = '<foreach collection="values" item="item"><include refid="add"/></foreach>';
        $xml = <<<XML
            <mapper namespace="Test\Generated\IncludedScopes">
              <sql id="add">{$condition}</sql>
              <sql id="loop">{$loop}</sql>
              <select id="sum" resultType="array">
                SELECT 0 <include refid="add"/>
                <include refid="loop"/><include refid="loop"/>
                <foreach collection="other" item="unused" index="item"><include refid="add"/></foreach>
                AS total
              </select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $mapping = $compiler->compileXml($xml);
        self::assertCount(3, $mapping->mapper->getStatement('sum')->inputs->localInputs);
        $files = $generator->generate($mapping);
        $inline = str_replace(['<include refid="loop"/>', '<include refid="add"/>'], [$loop, $condition], $xml);
        self::assertSame($generator->generate($compiler->compileXml($inline))->all(), $files->all());
        GeneratedClasses::load($files);
        $db = new PdoClient(new SqliteAccess([]));
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        self::assertSame([['total' => 38]], $mapper->sum(item: 10, values: [2, null, 3], other: [7 => 1, 11 => 2]));
        self::assertSame([10, 2, 3, 2, 3, 7, 11], array_values($calls[0][1]));
        self::assertSame(7, substr_count($calls[0][0], ':'));
        self::assertSame([['total' => 0]], $mapper->sum(item: null, values: [], other: []));
        self::assertSame(['SELECT 0 AS total', null], $calls[1]);
        self::assertCount(2, $calls);
    }

    public function testSiblingLoopsAndNestedFallbackRespectShadowing(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\LoopShadows">
  <select id="pick" resultType="array">
    <bind name="id" value="first"/>
    SELECT #{id} AS n
    <foreach collection="groups" index="id" item="group" open=" UNION ALL " separator=" UNION ALL ">
      <foreach collection="group" item="id" separator=" UNION ALL " empty="SELECT #{id}">
        <bind name="copy" value="id"/>
        <if test="copy != null">SELECT #{copy}</if>
      </foreach>
      UNION ALL SELECT #{id}
    </foreach>
    <foreach collection="ids" item="id" open=" UNION ALL " separator=" UNION ALL ">
      SELECT #{id} /* '--2 #{id}' */
    </foreach>
    UNION ALL SELECT #{id}
  </select>
</mapper>
XML);
        // The apparent dialect difference is inside a comment in every variant.
        self::assertSame([], $mapping->select('pick')->sql->alternatives);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        $rows = $mapper->pick(first: 7, groups: [10 => [null], 20 => [1, 2]], ids: [3, 4]);
        self::assertSame([7, 10, 10, 1, 2, 20, 3, 4, 7], array_column($rows, 'n'));
    }

    public function testSimpleListNormalizesOnlyTheFinalStatement(): void
    {
        $path = ProjectRoot::path('tests/fixtures/xml/e2e/e2e-post-comments-batch.xml');
        $mapping = (new MappingCompiler())->compileFile($path);
        $files = (new StubGenerator())->generate($mapping)->all();
        $class = $mapping->symbols->dataAccess;
        $source = new GeneratedClassSource($files[str_replace('\\', '/', $class) . '.php'], $class);
        $code = $source->publicMethod('findUsersByIds');
        self::assertSame(1, substr_count($code, 'foreach ('));
        self::assertSame(1, substr_count($code, '::normalizeSql('));
        self::assertStringNotContainsString('replaceParamKeys', $code);
        self::assertStringNotContainsString('SqlLexer', $code);
        self::assertStringNotContainsString('providerCapabilities()', $code);
        self::assertStringContainsString('Dynamic foreach bind key collision', $code);
    }

    public function testForeachMapGeneratesKeyValueLoop(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-foreach-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertMatchesRegularExpression('/as \$__index(\d+) => \$__item\1/', $code);
        $this->assertStringContainsString('1=0', $code);
    }

    public function testForeachEmptyBindIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-foreach-empty-binds.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('(:user__id)', $code);
        $this->assertStringNotContainsString('(:user.id)', $code);
        $this->assertStringContainsString('(:fallbackId)', $code);
        $this->assertStringContainsString("['fallbackId'] = \$fallbackId", $code);
    }
}

final readonly class IterationScope
{
    public function __construct(public int $bucket) {}
}

interface IterationMethods
{
    public function byIds(int $tenantId, array $ids): array;
    public function byPairs(int $tenantId, array $buckets, array $ids): array;
    public function filtered(int $tenantId, ?string $label): array;
    public function activeIds(int $tenantId, array $ids): array;
    public function rename(int $tenantId, int $id, ?string $label): int;
    public function byScope(int $tenantId, IterationScope $scope, array $ids): array;
    public function byLabels(int $tenantId, array $labels): array;
}

interface GroupMethods
{
    public function find(array $groups): array;
}
