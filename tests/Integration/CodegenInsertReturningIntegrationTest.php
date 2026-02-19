<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenInsertReturningIntegrationTest extends TestCase
{
    public function testInsertReturningUsesRowsInGeneratedMapper(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('function insertUser', $mapperCode);
        $this->assertStringContainsString('$result = $this->dataAccess->insertUser', $mapperCode);
        $this->assertStringContainsString("\$data = \$result['rows'] ?? \$result['data'] ?? null;", $mapperCode);
        $this->assertStringContainsString(
            '\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey($user, \'id\', $cast);',
            $mapperCode
        );
        $this->assertStringNotContainsString('lastInsertId', $mapperCode);

        $this->assertStringContainsString('RETURNING id', $dataAccessCode);
        $this->assertStringNotContainsString('__selectKeyForInsertUser', $dataAccessCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
