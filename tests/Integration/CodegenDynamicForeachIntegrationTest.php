<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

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
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
    }

    private function repository(): IterationMethods
    {
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $db = $clients->get('default');
        $db->update('CREATE TABLE entries (id INTEGER PRIMARY KEY, bucket INTEGER, tenant_id INTEGER, label TEXT)');
        $db->update("INSERT INTO entries VALUES (0, 10, 12, 'z'), (1, 10, 11, 'a'), (2, 10, 3, 'a'), (3, 20, 11, 'b')");
        return new \Test\Generated\Iteration\IterationRepository(\Test\Generated\Iteration\IterationRegistry::create($clients));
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

    public function testEmptyListReachesForeachFallbackInsideNullCheck(): void
    {
        $xml = file_get_contents($this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach.xml'));
        // Other fixtures generate a different mapper in the same namespace.
        $mapping = (new MappingCompiler())->compileXml(str_replace(
            'namespace="Archetype\Codegen\User\ExampleUser"', 'namespace="Test\Generated\EmptyIds"', $xml,
        ));
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, uuid TEXT)');
        $db->insert("INSERT INTO users VALUES (1, 'one', 'a'), (2, 'two', 'b'), (3, 'three', 'c')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = \Test\Generated\EmptyIds\EmptyIdsRegistry::create($clients);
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
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $query = \Test\Generated\Groups\GroupsRegistry::create($clients);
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

    public function testForeachGeneratesRuntimeLoop(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('applyTrim', $code);
        $this->assertStringContainsString('foreach', $code);
        $this->assertStringContainsString('SqlParameters::replaceParamKeys', $code);
        $this->assertStringContainsString("__foreach_local_", $code);
        $this->assertStringContainsString("Dynamic foreach bind key collision", $code);
    }

    public function testForeachMapGeneratesKeyValueLoop(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach-map.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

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
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach-empty-binds.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('(:user__id)', $code);
        $this->assertStringNotContainsString('(:user.id)', $code);
        $this->assertStringContainsString('(:fallbackId)', $code);
        $this->assertStringContainsString("['fallbackId'] = \$fallbackId", $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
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
