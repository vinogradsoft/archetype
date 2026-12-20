<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphDeleteBatchTest extends TestCase
{
    public function testDeleteBatchIsCalledForOwnedCollections(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-delete-batch.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDeleteBatch/ExampleDeleteBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteUserGraph');
        $this->assertStringContainsString('$this->deleteProjectsBatch(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$__rel\\d+\\s+as\\s+\\$__chunkItem\\d+\\b/', $deleteBlock);

        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $batchPos = strpos($deleteBlock, '$this->deleteProjectsBatch(');
        $this->assertNotFalse($deletePos);
        $this->assertNotFalse($batchPos);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
