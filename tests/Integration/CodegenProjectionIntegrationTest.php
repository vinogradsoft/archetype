<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Generated\Totals\SaleProjection;
use Test\Generated\Totals\TotalsRegistry;
use Test\Support\SqliteAccess;

final class CodegenProjectionIntegrationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $map = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Totals" interface="Test\Integration\SaleQueries"
        tenantColumn="owner_id" tenantParam="owner" globalFilter="active = 1">
  <projection id="SaleProjection">
    <field name="category" column="category"/>
    <field name="amount" column="amount"/>
    <sum name="total" column="amount"/>
    <count name="entries" column="*"/>
  </projection>
  <select id="sales" projection="SaleProjection" resultType="array">
    SELECT /*projection*/ FROM sales /*groupBy*/ ORDER BY category
  </select>
  <select id="filteredSales" projection="SaleProjection" resultType="array">
    SELECT /*projection*/ FROM sales
    <where><if test="minimum != null">AND amount &gt;= #{minimum}</if></where>
    /*groupBy*/ ORDER BY category
  </select>
</mapper>
XML);
        foreach ((new StubGenerator())->write($map, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
    }

    private function sales(): SaleQueries
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE sales (owner_id INT, category TEXT, amount INT, active INT)');
        $db->update("INSERT INTO sales VALUES (1,'a',2,1), (1,'a',7,1), (1,'b',3,1), (1,'b',9,0), (2,'a',8,1)");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return new \Test\Generated\Totals\TotalsRepository(TotalsRegistry::create($clients));
    }

    public function testStaticPoliciesFilterBeforeGrouping(): void
    {
        $report = (new SaleProjection())->selectCategory()->selectTotal()->groupByCategory();
        $sales = $this->sales();
        self::assertSame([['category' => 'a', 'total' => 9], ['category' => 'b', 'total' => 3]], $sales->sales(1, $report));
        self::assertSame([['category' => 'a', 'total' => 8]], $sales->sales(2, $report));
    }

    public function testOptionalConditionsAndGroupMarkerKeepTheirSqlOrder(): void
    {
        $report = (new SaleProjection())->selectCategory()->selectEntries()->groupByCategory();
        $sales = $this->sales();
        self::assertSame([2, 1], array_column($sales->filteredSales(1, null, $report), 'entries'));
        self::assertSame([['category' => 'a', 'entries' => 1]], $sales->filteredSales(1, 5, $report));
        self::assertSame([['category' => 'a'], ['category' => 'a'], ['category' => 'b']],
            $sales->filteredSales(1, null, (new SaleProjection())->selectCategory()));
    }

    public function testOnlyRealProjectionMarkersAreReplaced(): void
    {
        $select = (new SaleProjection())->selectCategory();
        $quoted = <<<'SQL'
'/*projection*/', "/*groupBy*/", $$/*projection*/$$, $tag$/*groupBy*/$tag$
SQL;
        self::assertSame(
            "SELECT category AS \"category\", {$quoted} FROM sales -- /*projection*/",
            $select->apply("SELECT /*projection*/, {$quoted} FROM sales -- /*projection*/")
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('groupBy placeholder not found');
        $select->groupByCategory()->apply("SELECT /*projection*/, '/*groupBy*/' FROM sales");
    }

    public function testMarkerCommentsSeparateAdjacentTokensEvenWithoutWhitespace(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $select = (new SaleProjection())->selectCategory();
        $query = "SELECT/*projection*/FROM (SELECT 'b' AS category UNION ALL SELECT 'b') s/*groupBy*/ORDER BY category";
        self::assertSame([['category' => 'b'], ['category' => 'b']], $db->select($select->apply($query)));
        $select->selectEntries()->groupByCategory();
        self::assertSame([['category' => 'b', 'entries' => 2]], $db->select($select->apply($query)));
    }

    public function testProjectionMustDeclareAtLeastOneChoice(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("projection 'Fields' requires at least one field or aggregate");
        (new MapperXmlParser())->parseString('<mapper namespace="Test\EmptyFields"><projection id="Fields"/></mapper>');
    }

    public function testAliasesAreUniqueAcrossFieldsAndAggregates(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Duplicate name 'cost' in projection 'Fields'");
        (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\Aliases">
  <projection id="Fields">
    <sum name="cost" column="amount"/>
    <field name="cost" column="price"/>
  </projection>
</mapper>
XML);
    }

    public function testStaticProjectionRequiresAMarkerOutsideQuotes(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('requires /*projection*/ placeholder');
        (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\MissingMarker">
  <projection id="Fields"><field name="amount" column="amount"/></projection>
  <select id="rows" projection="Fields" resultType="array">SELECT '/*projection*/' FROM sales</select>
</mapper>
XML);
    }

    public function testGroupingByAnotherFieldCannotReturnAnArbitraryAmount(): void
    {
        $projection = (new SaleProjection())->selectAmount()->selectEntries()->groupByCategory();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('amount');
        $projection->apply('SELECT /*projection*/ FROM sales /*groupBy*/');
    }

    /** @dataProvider invalidStarAggregates */
    public function testOnlyCountCanAggregateAStar(string $function): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('COUNT(*)');
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Test\InvalidStar">
  <projection id="Fields"><$function name="total" column="*"/></projection>
</mapper>
XML);
    }

    public static function invalidStarAggregates(): iterable
    {
        foreach (['sum', 'avg', 'min', 'max'] as $function) {
            yield [$function];
        }
    }

    public function testProjectionClassAndSelectWiringAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-projection.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping);

        $projectionPath = 'Archetype/Codegen/Projection/ExampleProjection/UserStatsProjection.php';
        $this->assertArrayHasKey($projectionPath, $files);
        $projectionCode = $files[$projectionPath];
        $this->assertStringContainsString('final class UserStatsProjection', $projectionCode);
        $this->assertStringContainsString('function selectStatus', $projectionCode);
        $this->assertStringContainsString('function selectTotal', $projectionCode);
        $this->assertStringContainsString('function groupByStatus', $projectionCode);
        $this->assertStringContainsString('function apply', $projectionCode);

        $dataAccessPath = 'Archetype/Codegen/Projection/ExampleProjection/ExampleProjectionDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($dataAccessCode, 'findUserStats');
        $this->assertStringContainsString('->apply($sql)', $methodBlock);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

interface SaleQueries
{
    public function sales(int $owner, SaleProjection $projection): array;
    public function filteredSales(int $owner, ?int $minimum, SaleProjection $projection): array;
}
