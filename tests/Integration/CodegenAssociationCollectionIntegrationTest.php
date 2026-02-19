<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenAssociationCollectionIntegrationTest extends TestCase
{
    public function testAssociationAndCollectionGenerateGroupingCode(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-post-nested.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringNotContainsString('buildKey', $mapperCode);
        $this->assertStringContainsString("isset(\$row['", $mapperCode);
        $this->assertStringContainsString('rowHasAnyValue', $mapperCode);
        $this->assertStringContainsString('collectionBuckets', $mapperCode);
        $this->assertStringContainsString("assignKey(\$root, 'comments'", $mapperCode);

        $constructorPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);
        $constructorCode = $files[$constructorPath];

        $this->assertStringContainsString('function buildForPost(array $row, string $prefix = \'\')', $constructorCode);
        $this->assertStringContainsString('$key = $prefix .', $constructorCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
