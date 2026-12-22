<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenWriteGraphDetachBatchTest extends TestCase
{
    public function testDetachBatchIsCalledBeforeDelete(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-detach-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetachBatch/ExampleDetachBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $deleteBlock = $mapper->publicMethod('deleteUserGraph');
        $this->assertStringContainsString('$this->executeDetachProjectsBatchDml(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$__rel\\d+\\s+as\\s+\\$__chunkItem\\d+\\b/', $deleteBlock);
        $detachPos = strpos($deleteBlock, '$this->executeDetachProjectsBatchDml(');
        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $this->assertNotFalse($detachPos);
        $this->assertNotFalse($deletePos);
        $this->assertLessThan($deletePos, $detachPos);
    }
}
