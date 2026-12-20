<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenIdentityMapIntegrationTest extends TestCase
{
    public function testSelectUsesIdentityMapWhenIdColumnsPresent(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $methodBlock = $this->extractMethodBlock($mapperCode, 'getUser');
        $this->assertStringContainsString('identityStore->get', $methodBlock);
        $this->assertStringContainsString('identityStore->put', $methodBlock);
        $this->assertStringNotContainsString('MapperHelper::buildKey', $methodBlock);
        $this->assertStringContainsString("isset(\$row['id'])", $methodBlock);
        $this->assertStringContainsString('setIdentityMap', $mapperCode);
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
