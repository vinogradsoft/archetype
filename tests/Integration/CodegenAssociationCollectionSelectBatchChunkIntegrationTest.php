<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenAssociationCollectionSelectBatchChunkIntegrationTest extends TestCase
{
    public function testBatchSelectChunkingIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-nested-select-batch-chunk.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Post/ExampleNested/ExampleNestedMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $this->assertStringContainsString('findUsersByIds', $mapperCode);
        $this->assertStringContainsString('array_chunk($__relKeys1, 2)', $mapperCode);
        $this->assertStringContainsString('$this->dataAccess->findUsersByIds($__chunk)', $mapperCode);
    }
}
