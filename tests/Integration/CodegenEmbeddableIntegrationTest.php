<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Runtime\MapperHelper;
use PHPUnit\Framework\TestCase;

final class CodegenEmbeddableIntegrationTest extends TestCase
{
    public function testNullIfAnyChecksTheEntireRowBeforeConvertingValues(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\OptionalPrice">
              <embeddableMap id="Money" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Money"
                             nullIfAny="true" constructor="auto">
                <result property="amount" column="amount" cast="strict:int" required="true"/>
                <result property="currency" column="currency"/>
              </embeddableMap>
              <resultMap id="Product" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <id property="id" column="id"/>
                <embeddable property="price" map="Money" columnPrefix="price_"/>
              </resultMap>
            </mapper>
            XML);
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, $this->rootPath('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new OptionalPrice\OptionalPriceObjectConstructor();
        $row = ['id' => 1, 'price_amount' => 'unknown', 'price_currency' => null];
        self::assertNull(MapperHelper::readKey($builder->buildForProduct($row), 'price'));
        $row['price_currency'] = 'EUR';
        $row['price_amount'] = '15';
        $money = MapperHelper::readKey($builder->buildForProduct($row), 'price');
        self::assertSame(15, MapperHelper::readKey($money, 'amount'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing column: price_currency');
        $builder->buildForProduct(['id' => 1, 'price_amount' => null]);
    }

    public function testEmbeddableMapGeneratesBuilderAndSnapshot(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-embeddable.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $objectConstructorPath = 'Archetype/Codegen/Embeddable/ExampleEmbeddable/ExampleEmbeddableObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);
        $objectCode = $files[$objectConstructorPath];

        $this->assertStringContainsString('buildEmbeddableForMoney', $objectCode);
        $this->assertStringContainsString("\$buildEmbeddableForMoney(\$row, \$prefix . 'price_')", $objectCode);
        $this->assertStringContainsString('if ($val_amount === null && $val_currency === null)', $objectCode);
        $this->assertStringContainsString('Missing required field: amount', $objectCode);

        $mapperPath = 'Archetype/Codegen/Embeddable/ExampleEmbeddable/ExampleEmbeddableMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $block = $this->extractMethodBlock($mapperCode, 'snapshotProduct');
        $this->assertStringContainsString("'price_amount' =>", $block);
        $this->assertStringContainsString("'price_currency' =>", $block);
    }

    public function testConstructorAndBoundHydratorReadEachPrefixIndependently(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Integration\EmbeddedRoute">
  <embeddableMap id="Point" type="Test\Integration\RoutePoint" nullIfAll="true">
    <result property="x" column="position"/>
  </embeddableMap>
  <resultMap id="Route" type="Test\Integration\Route" constructor="auto">
    <id property="id" column="id"/>
    <embeddable property="start" map="Point" columnPrefix="from_"/>
    <embeddable property="end" map="Point" columnPrefix="to_"/>
  </resultMap>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, $this->rootPath('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new EmbeddedRoute\EmbeddedRouteObjectConstructor();
        $route = $builder->buildForRoute(['r_id' => 1, 'r_from_position' => 4, 'r_to_position' => null], 'r_');
        self::assertSame(4, MapperHelper::readKey($route->start, 'x'));
        self::assertNull($route->end);
        $builder->hydrateForRoute($route, ['id' => 2, 'from_position' => null, 'to_position' => 9]);
        self::assertSame(2, $route->id);
        self::assertNull($route->start);
        self::assertSame(9, MapperHelper::readKey($route->end, 'x'));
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

final class RoutePoint
{
    private int $x;
}

final class Route
{
    public function __construct(public int $id, public ?RoutePoint $start, public ?RoutePoint $end) {}
}
