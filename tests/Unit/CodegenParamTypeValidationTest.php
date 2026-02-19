<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenParamTypeValidationTest extends TestCase
{
    public function testRejectsUnionParamType(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/params/invalid-union.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testAllowsNullableParamType(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/params/nullable-param.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $this->assertSame(
            'Archetype\\Codegen\\User\\ExampleUser\\Nullable\\NullableRepository',
            $mapper->getInterface()
        );

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame('Archetype\\Codegen\\User\\ExampleUser\\User', $statement->getReturnType());
        $this->assertTrue($statement->returnAllowsNull());
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
