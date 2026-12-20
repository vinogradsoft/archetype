<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenInsertReturningObjectIterableIntegrationTest extends TestCase
{
    public function testInsertReturningStarObjectIterableBuildsItems(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-returning-object-iterable.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('function insertUser', $mapperCode);
        $this->assertStringContainsString(': iterable', $mapperCode);
        $this->assertStringContainsString('buildForUser', $mapperCode);
        $this->assertStringContainsString('return $items;', $mapperCode);
        $this->assertStringNotContainsString('lastInsertId', $mapperCode);

        $this->assertStringContainsString('RETURNING *', $dataAccessCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
