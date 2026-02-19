<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenWriteGraphGeneratedIdTest extends TestCase
{
    public function testGeneratedIdAssignsInsertResult(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/write-graph/write-graph-generated-id.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/User/ExampleGeneratedId/ExampleGeneratedIdMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBlock = $this->extractMethodBlock($mapperCode, 'insertUserGraph');
        $this->assertStringContainsString('$__insertResult = $this->insertUser(', $insertBlock);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$entity, 'id', \$__insertResult);",
            $insertBlock
        );
        $this->assertStringContainsString('identityPut', $insertBlock);

        $this->assertStringContainsString('function updateUserFields', $mapperCode);
        $this->assertStringContainsString('function persistUserMissingId', $mapperCode);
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
