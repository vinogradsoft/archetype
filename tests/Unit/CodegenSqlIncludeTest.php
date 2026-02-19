<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSqlIncludeTest extends TestCase
{
    public function testSqlIncludeIsExpanded(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-include.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);

        $normalized = $this->normalizeSql($statement->getSql());
        $this->assertSame(
            'SELECT id, username, uuid FROM users WHERE id = :id',
            $normalized
        );
    }

    public function testSqlIncludeUnknownRefidFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/include/include-missing.xml');

        $this->assertFileExists($path);
        $this->expectException(\Archetype\Codegen\Parser\MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testSqlIncludeCycleFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/include/include-cycle.xml');

        $this->assertFileExists($path);
        $this->expectException(\Archetype\Codegen\Parser\MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testNestedSqlIncludeIsExpanded(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/include/include-nested.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame(
            'SELECT id, username, uuid FROM users WHERE id = :id',
            $statement->getSql()
        );
    }

    public function testSqlWhitespaceIsNormalized(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/sql/sql-formatting.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame(
            "SELECT 'a  b' AS val, id FROM users WHERE id = :id",
            $statement->getSql()
        );
    }

    private function normalizeSql(string $sql): string
    {
        return trim(preg_replace('/\\s+/', ' ', $sql) ?? $sql);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
