<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenOptimisticLockFieldsTest extends TestCase
{
    public function testOptimisticLockAddsVersionToFieldsUpdate(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/examples/optimistic-lock-fields.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/User/ExampleOptimisticFields/ExampleOptimisticFieldsMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $selfBlock = $this->extractMethodBlock($mapperCode, 'updateUserSelf');
        $this->assertStringContainsString("'version' => true", $selfBlock);

        $fieldsBlock = $this->extractMethodBlock($mapperCode, 'updateUserFields');
        $this->assertStringContainsString("array_key_exists('version', \$fields)", $fieldsBlock);
        $this->assertStringContainsString("\$fields['version'] = true", $fieldsBlock);
        $this->assertStringContainsString('OptimisticLockException', $fieldsBlock);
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
