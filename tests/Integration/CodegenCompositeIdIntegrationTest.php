<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenCompositeIdIntegrationTest extends TestCase
{
    public function testCompositeIdExtractReturnsArray(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-composite-id.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Composite/ExampleComposite/ExampleCompositeMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);

        $code = $files[$mapperPath];

        $this->assertStringContainsString('return [$id0, $id1];', $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
