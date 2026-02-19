<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenResultMapCrudLinksTest extends TestCase
{
    public function testCrudLinksAreParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-crud-links.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $map = $mapper->getResultMap('UserMap');
        $this->assertNotNull($map);
        $this->assertSame('insertUser', $map->getInsertId());
        $this->assertSame('updateUser', $map->getUpdateId());
        $this->assertSame('deleteUser', $map->getDeleteId());
    }

    public function testMissingCrudStatementFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-crud-links-missing.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testWrongKindCrudStatementFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/resultmap/resultmap-crud-links-wrong-kind.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
