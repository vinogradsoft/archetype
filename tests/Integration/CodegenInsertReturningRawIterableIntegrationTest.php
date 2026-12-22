<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenInsertReturningRawIterableIntegrationTest extends TestCase
{
    public function testInsertReturningStarRawIterableReturnsRows(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-returning-star-nomap-iterable.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $insert = $mapper->publicMethod('insertUser');

        self::assertStringContainsString('$this->dataAccess->insertUser($username, $uuid)', $insert);
        self::assertStringContainsString('): iterable', $insert);
        self::assertStringContainsString("\$rows = \$result['rows'];", $insert);
        self::assertStringContainsString('return $rows;', $insert);
        self::assertStringNotContainsString('buildForUser(', $insert);

        self::assertStringContainsString('RETURNING *', $dataAccess->publicMethod('insertUser'));
    }
}
