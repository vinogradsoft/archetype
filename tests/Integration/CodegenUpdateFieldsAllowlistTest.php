<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenUpdateFieldsAllowlistTest extends TestCase
{
    public function testAllowlistUsesWriteMapUpdateFields(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-update-allowlist.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Allowlist/ExampleAllowlist/ExampleAllowlistMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $code = $files[$mapperPath];

        $block = $this->extractMethodBlock($code, 'updateUserFieldsAllowlist');
        $this->assertStringContainsString("'name' => true", $block);
        $this->assertStringContainsString("'email' => true", $block);
        $this->assertStringNotContainsString('status', $block);
        $this->assertStringNotContainsString("'id' => true", $block);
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
