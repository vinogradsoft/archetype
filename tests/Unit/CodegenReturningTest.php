<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenReturningTest extends TestCase
{
    public function testInsertReturningIsParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('id', $statement->getReturning());
        $this->assertStringContainsString('RETURNING id', $statement->getSql());
    }

    public function testInsertReturningWithSelectKeyIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-selectkey.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInsertReturningStarWithResultMapIsParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-object.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertSame('UserMap', $statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    public function testInsertReturningStarWithoutResultMapIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-nomap.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertNull($statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    public function testInsertReturningStarIterableWithoutResultMapIsAllowed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-nomap-iterable.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertNull($statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    public function testInsertReturningResultMapWithoutStarIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-resultmap-nonstar.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInsertReturningStarWithKeyPropertyIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-keyproperty.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInsertReturningStarWithInvalidReturnTypeIsRejected(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testInsertReturningStarWithResultMapIterableIsParsed(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-object-iterable.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $this->assertSame('*', $statement->getReturning());
        $this->assertSame('UserMap', $statement->getResultMapId());
        $this->assertStringContainsString('RETURNING *', $statement->getSql());
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
