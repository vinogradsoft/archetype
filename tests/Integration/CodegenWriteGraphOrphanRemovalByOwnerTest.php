<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphOrphanRemovalByOwnerTest extends TestCase
{
    public function testOrphanRemovalByOwnerMethodIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-orphan-removal-by-owner.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/Relations/ExampleOrphanRemovalByOwner/ExampleOrphanRemovalByOwnerMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $byOwnerBlock = $this->extractMethodBlock($mapperCode, 'deleteUserProjectsOrphansByOwner');
        $this->assertStringContainsString('$this->deleteProjectsByUserId(', $byOwnerBlock);
        $this->assertStringContainsString("MapperHelper::readKey(\$owner, 'id')", $byOwnerBlock);

        $dispatchBlock = $this->extractMethodBlock($mapperCode, 'removeOrphansByOwner');
        $this->assertStringContainsString(
            "if (\$owner::class === \\Archetype\\Codegen\\Relations\\ExampleOrphanRemovalByOwner\\User::class && \$relation === 'projects')",
            $dispatchBlock
        );
        $this->assertStringContainsString('$this->deleteUserProjectsOrphansByOwner($owner);', $dispatchBlock);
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
