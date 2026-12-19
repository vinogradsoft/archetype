<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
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
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        return new \Test\Generated\Inputs\InputsRepository(\Test\Generated\Inputs\InputsRegistry::create($clients));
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
        $files = $generator->generate($mapping);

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
}
