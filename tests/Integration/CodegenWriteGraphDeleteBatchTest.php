<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphDeleteBatchTest extends TestCase
{
    public function testDeleteBatchIsCalledForOwnedCollections(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-delete-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDeleteBatch/ExampleDeleteBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $deleteBlock = $mapper->publicMethod('deleteUserGraph');
        $this->assertStringContainsString('$this->executeDeleteProjectsBatchDml(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$__rel\\d+\\s+as\\s+\\$__chunkItem\\d+\\b/', $deleteBlock);

        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $batchPos = strpos($deleteBlock, '$this->executeDeleteProjectsBatchDml(');
        $this->assertNotFalse($deletePos);
        $this->assertNotFalse($batchPos);
    }
}
