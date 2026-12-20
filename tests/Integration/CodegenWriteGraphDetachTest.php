<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphDetachTest extends TestCase
{
    public function testDetachStatementIsCalledBeforeDelete(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-detach.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleDetach/ExampleDetachMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteUserGraph');
        $this->assertStringContainsString('$this->detachUserProjects(', $deleteBlock);
        $this->assertStringContainsString('$this->detachUserProject(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        $this->assertStringContainsString('identityStore->remove', $deleteBlock);
        $this->assertStringContainsString(
            '$this->detachUserProjects($entity, \\Archetype\\Codegen\\Runtime\\MapperHelper::readKey($entity, \'id\')',
            $deleteBlock
        );
        $detachPos = strpos($deleteBlock, '$this->detachUserProjects(');
        $detachChildPos = strpos($deleteBlock, '$this->detachUserProject(');
        $foreachPos = strpos($deleteBlock, 'foreach');
        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $this->assertNotFalse($detachPos);
        $this->assertNotFalse($detachChildPos);
        $this->assertNotFalse($foreachPos);
        $this->assertNotFalse($deletePos);
        $this->assertLessThan($deletePos, $detachPos);
        $this->assertLessThan($deletePos, $detachChildPos);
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
