<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenAssociationCollectionSelectBatchCompositeIntegrationTest extends TestCase
{
    public function testBatchCompositeSelectGeneratesTupleKeys(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-composite.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('findUsersByIdAndTenant', $mapperCode);
        $this->assertStringContainsString('array_values($__relKeys', $mapperCode);
        $this->assertStringContainsString('serialize([', $mapperCode);
    }
}
