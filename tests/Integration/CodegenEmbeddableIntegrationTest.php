<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenEmbeddableIntegrationTest extends TestCase
{
    public function testEmbeddableMapGeneratesBuilderAndSnapshot(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-embeddable.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $objectConstructorPath = 'Archetype/Codegen/Embeddable/ExampleEmbeddable/ExampleEmbeddableObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);
        $objectCode = $files[$objectConstructorPath];

        $this->assertStringContainsString('buildEmbeddableForMoney', $objectCode);
        $this->assertStringContainsString("\$this->buildEmbeddableForMoney(\$row, \$prefix . 'price_')", $objectCode);
        $this->assertStringContainsString('if (!$__hasAny)', $objectCode);
        $this->assertStringContainsString('Missing required field: amount', $objectCode);

        $mapperPath = 'Archetype/Codegen/Embeddable/ExampleEmbeddable/ExampleEmbeddableMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $block = $this->extractMethodBlock($mapperCode, 'snapshotProduct');
        $this->assertStringContainsString("'price_amount' =>", $block);
        $this->assertStringContainsString("'price_currency' =>", $block);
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
