<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphUpdateBatchTest extends TestCase
{
    public function testUpdateBatchIsCalledForOwnedCollections(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-update-batch.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Relations/ExampleUpdateBatch/ExampleUpdateBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateUserGraph');
        $this->assertStringContainsString('$this->updateProjectsBatch(', $updateBlock);
        $this->assertStringContainsString('$this->updateUserSelf(', $updateBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$__rel\\d+\\s+as\\s+\\$__chunkItem\\d+\\b/', $updateBlock);

        $batchPos = strpos($updateBlock, '$this->updateProjectsBatch(');
        $selfPos = strpos($updateBlock, '$this->updateUserSelf(');
        $this->assertNotFalse($batchPos);
        $this->assertNotFalse($selfPos);
        $this->assertLessThan($selfPos, $batchPos);

        $fieldsBlock = $this->extractMethodBlock($mapperCode, 'updateUserGraphFields');
        $this->assertStringContainsString('$this->updateProjectsBatch(', $fieldsBlock);
        $this->assertStringContainsString('$this->updateUserFields(', $fieldsBlock);
        $this->assertMatchesRegularExpression('/\\bforeach\\s*\\(\\$__rel\\d+\\s+as\\s+\\$__chunkItem\\d+\\b/', $fieldsBlock);
        $batchFieldsPos = strpos($fieldsBlock, '$this->updateProjectsBatch(');
        $fieldsPos = strpos($fieldsBlock, '$this->updateUserFields(');
        $this->assertNotFalse($batchFieldsPos);
        $this->assertNotFalse($fieldsPos);
        $this->assertLessThan($fieldsPos, $batchFieldsPos);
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
