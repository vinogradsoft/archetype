<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenInsertReturningRawIntegrationTest extends TestCase
{
    public function testInsertReturningStarRawModeReturnsRowArray(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-star-nomap.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('function insertUser', $mapperCode);
        $this->assertStringContainsString(': array', $mapperCode);
        $this->assertStringContainsString('$rows = is_array($data) ? $data : [];', $mapperCode);
        $this->assertStringContainsString('$row = $rows[0] ?? null;', $mapperCode);
        $this->assertStringNotContainsString('buildForUser', $mapperCode);

        $this->assertStringContainsString('RETURNING *', $dataAccessCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
