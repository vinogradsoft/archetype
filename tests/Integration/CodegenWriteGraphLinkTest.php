<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphLinkTest extends TestCase
{
    public function testLinkRelationsAreWiredIntoGraphs(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-link.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleLink/ExampleLinkMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBlock = $this->extractMethodBlock($mapperCode, 'insertUserGraph');
        $this->assertStringContainsString('$this->insertUser(', $insertBlock);
        $this->assertStringContainsString('$this->linkUserProject(', $insertBlock);
        $insertPos = strpos($insertBlock, '$this->insertUser(');
        $linkPos = strpos($insertBlock, '$this->linkUserProject(');
        $this->assertNotFalse($insertPos);
        $this->assertNotFalse($linkPos);
        $this->assertLessThan($linkPos, $insertPos);

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateUserGraph');
        $this->assertStringContainsString('$this->unlinkUserProjects(', $updateBlock);
        $this->assertStringContainsString('$this->linkUserProject(', $updateBlock);
        $this->assertStringNotContainsString('$this->unlinkUserProject(', $updateBlock);
        $unlinkPos = strpos($updateBlock, '$this->unlinkUserProjects(');
        $linkPos = strpos($updateBlock, '$this->linkUserProject(');
        $this->assertNotFalse($unlinkPos);
        $this->assertNotFalse($linkPos);
        $this->assertLessThan($linkPos, $unlinkPos);

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteUserGraph');
        $this->assertStringContainsString('$this->unlinkUserProjects(', $deleteBlock);
        $this->assertStringContainsString('$this->dataAccess->deleteUser(', $deleteBlock);
        $this->assertStringNotContainsString('$this->unlinkUserProject(', $deleteBlock);
        $unlinkPos = strpos($deleteBlock, '$this->unlinkUserProjects(');
        $deletePos = strpos($deleteBlock, '$this->dataAccess->deleteUser(');
        $this->assertNotFalse($unlinkPos);
        $this->assertNotFalse($deletePos);
        $this->assertLessThan($deletePos, $unlinkPos);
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
