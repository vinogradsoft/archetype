<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Update;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class CodegenDynamicSqlIntegrationTest extends TestCase
{
    private function queries(): NamedInputQueries
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Inputs" interface="Test\Integration\NamedInputQueries">
  <sql id="predicate">AND 1 = 0</sql>
  <select id="find" resultType="array">
    <bind name="active" value="flag"> <!-- flag --> </bind>
    SELECT 1 AS n WHERE 1 = 1
    <choose>
      <!-- hide the row when active -->
      <when test="active"> <include refid="predicate"> <!-- predicate --> </include></when>
    </choose>
  </select>
  <select id="fixed" resultType="array">
    SELECT #{sql} AS a, #{client} AS b, #{__arg1} AS c
  </select>
  <select id="dynamic" resultType="array">
    <bind name="client" value="trim(bind)"/>
    SELECT #{client} AS a, #{parts} AS b
    <if test="client != '' and sql != null">, #{sql} AS c</if>
  </select>
  <select id="loop" resultType="array">
    SELECT
    <foreach collection="items1" item="val" separator=",">#{val}</foreach>
    , #{v} AS tail_value, #{k} AS tail_key
  </select>
  <select id="objectValue" resultType="array">
    SELECT #{sql.name} AS a
    <if test="sql.name != null">, #{sql.name} AS b</if>
  </select>
  <select id="nullChecks" resultType="array">
    SELECT <choose><when test="value == ((null))">1</when><otherwise>0</otherwise></choose> AS missing
    <if test="null != (value)">, 1 AS present</if>
  </select>
  <select id="temperatures" resultType="array">
    WITH samples(temperature, active, label) AS (VALUES (-3, 1, 'a'), (0, 0, ''), (5, 1, 'b'))
    SELECT temperature FROM samples
    <where>
      <if test="minimum != null">AND temperature >= #{minimum}</if>
      <if test="active != null">AND active = #{active}</if>
      <if test="!(label == null)">AND label = #{label}</if>
    </where>
    ORDER BY temperature
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $mapper = \Test\Generated\Inputs\InputsRegistry::create($clients, new SessionContext());
        return new \Test\Generated\Inputs\InputsRepository($mapper);
    }

    public function testNamedArgumentsDoNotBecomeTheQueryOrClient(): void
    {
        $rows = $this->queries()->fixed(client: 'business', sql: 'label', __arg1: 'bound');
        self::assertSame([['a' => 'label', 'b' => 'business', 'c' => 'bound']], $rows);
    }

    public function testChooseWithoutOtherwiseCanExcludeRows(): void
    {
        $queries = $this->queries();
        self::assertSame([['n' => 1]], $queries->find(false));
        self::assertSame([], $queries->find(true));
    }

    public function testOnlyNullTakesTheNullBranchInIfAndChoose(): void
    {
        $queries = $this->queries();
        self::assertSame([['missing' => 1]], $queries->nullChecks(null));
        foreach ([0, 0.0, false, '', [], 1, true, 'abc', [1]] as $value) {
            self::assertSame([['missing' => 0, 'present' => 1]], $queries->nullChecks($value), var_export($value, true));
        }
    }

    public function testOptionalFiltersKeepZeroFalseAndEmptyString(): void
    {
        $queries = $this->queries();
        self::assertSame([-3, 0, 5], array_column($queries->temperatures(null, null, null), 'temperature'));
        self::assertSame([0, 5], array_column($queries->temperatures(0, null, null), 'temperature'));
        self::assertSame([0], array_column($queries->temperatures(null, false, null), 'temperature'));
        self::assertSame([0], array_column($queries->temperatures(null, null, ''), 'temperature'));
    }

    public static function updateMappings(): iterable
    {
        yield 'XML' => [false];
        yield 'attributes' => [true];
    }

    /** @dataProvider updateMappings */
    public function testOptionalUpdatePredicateKeepsZeroKey(bool $attributes): void
    {
        $compiler = new MappingCompiler();
        $mapping = $attributes
            ? $compiler->compileAttributes(NullKeyUpdates::class, SqlDialect::Sqlite)
            : $compiler->compileXml(<<<'XML'
<mapper namespace="Test\Generated\XmlUpdates" interface="Test\Integration\NullKeyUpdates">
  <update id="rename">
    UPDATE samples SET label = #{label}
    <where><if test="id != null">id = #{id}</if></where>
  </update>
  <update id="renameRequired">UPDATE samples SET label = #{label} WHERE id = #{id}</update>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE samples (id INTEGER PRIMARY KEY, label TEXT)');
        $db->insert("INSERT INTO samples VALUES (0, 'a'), (1, 'b'), (2, 'c')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $updates = new ($mapping->symbols->repository)($mapping->symbols->registry::create($clients, new SessionContext()));
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        foreach ([['rename', 0], ['rename', 1], ['renameRequired', 0]] as [$method, $id]) {
            $calls = [];
            $label = $method . $id;
            $affected = $updates->$method($id, $label);
            self::assertSame([['UPDATE samples SET label = :label WHERE id = :id', compact('label', 'id')]], $calls);
            self::assertSame(1, $affected);
            self::assertSame([['id' => $id]], $db->select('SELECT id FROM samples WHERE label = :label', ['label' => $label]));
        }
    }

    public function testDynamicBindAndTestUseOriginalArguments(): void
    {
        $queries = $this->queries();
        self::assertSame([['a' => 'one', 'b' => 'two', 'c' => 'three']], $queries->dynamic(' one ', 'two', 'three'));
        self::assertSame([['a' => 'one', 'b' => 'two']], $queries->dynamic(' one ', 'two', null));
        self::assertSame([['a' => '', 'b' => 'two']], $queries->dynamic('  ', 'two', 'three'));
    }

    public function testForeachTemporaryVariablesCannotChangeOtherBinds(): void
    {
        $rows = $this->queries()->loop(['first'], 'second', 'third');
        self::assertSame(['first', 'second', 'third'], array_values($rows[0]));
    }

    public function testObjectParametersRetainTheirProperties(): void
    {
        $queries = $this->queries();
        self::assertSame([['a' => 'one', 'b' => 'one']], $queries->objectValue((object)['name' => 'one']));
        self::assertSame([['a' => null]], $queries->objectValue((object)['name' => null]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Property 'name' not found on stdClass");
        $queries->objectValue(new \stdClass());
    }

    public function testDynamicSqlGeneratesRuntimeHelpers(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-dynamic.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('normalizeSql', $code);
        $this->assertStringContainsString('applyWhere', $code);
        $this->assertStringContainsString('applySet', $code);
        $this->assertStringContainsString('$parts = [];', $code);
        $this->assertStringContainsString('$bind = [];', $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

interface NamedInputQueries
{
    public function find(bool $flag): array;
    public function fixed(string $sql, string $client, string $__arg1): array;
    public function dynamic(string $bind, string $parts, ?string $sql): array;
    public function loop(array $items1, string $v, string $k): array;
    public function objectValue(object $sql): array;
    public function nullChecks(mixed $value): array;
    public function temperatures(?int $minimum, ?bool $active, ?string $label): array;
}

#[Mapper(namespace: 'Test\Generated\AttributeUpdates')]
interface NullKeyUpdates
{
    #[Update('UPDATE samples SET label = #{label} <where><if test="id != null">id = #{id}</if></where>')]
    public function rename(?int $id, string $label): int;

    #[Update('UPDATE samples SET label = #{label} WHERE id = #{id}')]
    public function renameRequired(int $id, string $label): int;
}
