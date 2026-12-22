<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphOrphanRemovalBatchTest extends TestCase
{
    public function testOrphanRemovalUsesDeleteBatchWhenConfigured(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-orphan-removal-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleOrphanRemovalBatch/ExampleOrphanRemovalBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $orphanBlock = $mapper->publicMethod('deleteUserProjectsOrphans');
        $this->assertStringContainsString('$this->executeDeleteProjectsBatchDml(', $orphanBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$items\\s+as\\s+\\$__chunkItem\\d+\\b/', $orphanBlock);
    }
}
