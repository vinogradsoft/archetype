<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Query\BindableQuery;
use Archetype\Query\Query;
use Archetype\Query\RawExpression;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class CodegenTextSubstitutionIntegrationTest extends TestCase
{
    public function testNestedQueriesHaveIndependentBindings(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\NestedQueries" textSubstitution="raw">
  <select id="fixed" resultType="array">
    SELECT CAST((${left}) AS INT) AS a, CAST((${right}) AS INT) AS b, CAST(#{__qb0} AS INT) AS c
  </select>
  <select id="dynamic" resultType="array">
    SELECT <if test="include"> CAST((${first}) AS INT) AS a, </if>
    <foreach collection="queries" item="q" index="qIndex" separator=",">CAST((${q}) AS INT) AS value_${qIndex}</foreach>
  </select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $queries = \Test\Generated\NestedQueries\NestedQueriesRegistry::create($clients);
        $first = new RawExpression('SELECT :__qb0', ['__qb0' => 1]);
        $second = new RawExpression('SELECT :__qb0', ['__qb0' => 2]);
        self::assertSame([['a' => 1, 'b' => 2, 'c' => 3]], $queries->fixed(left: $first, right: $second, __qb0: 3));
        $nested = [Query::raw('SELECT ?', [4]), Query::raw('SELECT ?', [5])];
        self::assertSame([['a' => 1, 'value_0' => 4, 'value_1' => 5]],
            $queries->dynamic(include: true, first: $first, queries: $nested));
        self::assertSame([['value_0' => 4, 'value_1' => 5]],
            $queries->dynamic(include: false, first: $first, queries: $nested));
    }

    public function testTypedSubqueryIsAcceptedInTextPosition(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Subquery" interface="Test\Integration\SubqueryMethods" textSubstitution="raw">
  <select id="one" resultType="array">SELECT CAST((${query}) AS INT) AS answer</select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $queries = \Test\Generated\Subquery\SubqueryRegistry::create($clients);
        self::assertSame([['answer' => 42]], $queries->one(Query::raw('SELECT ?', [42])));
    }

    public function testTextSubstitutionGeneratesReplaceCall(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-textsub.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleTextSub/ExampleTextSubDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];

        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\SqlParameters::replaceTextParams(\$sql, ['orderBy' => \$orderBy], 'identifier', \$bind)",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

interface SubqueryMethods
{
    public function one(BindableQuery $query): array;
}
