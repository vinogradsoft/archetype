<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphUpdateBatchNoSelfTest extends TestCase
{
    public function testUpdateGraphIsGeneratedWithoutUpdateSelf(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-update-batch-no-self.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Relations/ExampleUpdateBatch/ExampleUpdateBatchMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateUserGraph');
        $this->assertStringContainsString('$this->updateProjectsBatch(', $updateBlock);
        $this->assertStringNotContainsString('updateUserSelf', $updateBlock);
        $this->assertStringNotContainsString('function updateUserSelf', $mapperCode);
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
