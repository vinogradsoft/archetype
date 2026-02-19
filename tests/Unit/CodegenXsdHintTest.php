<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenXsdHintTest extends TestCase
{
    public function testParserAcceptsNoNamespaceSchemaLocationHint(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-xsd.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $this->assertSame('Archetype\\Codegen\\User\\ExampleUser', $mapper->getNamespace());
        $this->assertNotNull($mapper->getStatement('getUser'));
        $this->assertNotNull($mapper->getStatement('insertUser'));
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
