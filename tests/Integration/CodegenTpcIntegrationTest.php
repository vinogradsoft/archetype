<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenTpcIntegrationTest extends TestCase
{
    public function testTablePerClassCrudIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-tpc.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Tpc/ExampleTpc/ExampleTpcMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $insertBlock = $mapper->publicMethod('insertEagleGraph');
        $this->assertStringContainsString('$this->executeInsertEagleDml(', $insertBlock);

        $updateBlock = $mapper->publicMethod('updateEagleSelf');
        $this->assertStringContainsString('$this->executeUpdateEagleDml(', $updateBlock);

        $deleteBlock = $mapper->publicMethod('deleteEagleGraph');
        $this->assertStringContainsString('$this->executeDeleteEagleDml(', $deleteBlock);
    }
}
