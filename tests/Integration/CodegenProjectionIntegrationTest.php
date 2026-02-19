<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenProjectionIntegrationTest extends TestCase
{
    public function testProjectionClassAndSelectWiringAreGenerated(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-projection.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $projectionPath = 'Archetype/Codegen/Projection/ExampleProjection/UserStatsProjection.php';
        $this->assertArrayHasKey($projectionPath, $files);
        $projectionCode = $files[$projectionPath];
        $this->assertStringContainsString('final class UserStatsProjection', $projectionCode);
        $this->assertStringContainsString('function selectStatus', $projectionCode);
        $this->assertStringContainsString('function selectTotal', $projectionCode);
        $this->assertStringContainsString('function groupByStatus', $projectionCode);
        $this->assertStringContainsString('function apply', $projectionCode);

        $dataAccessPath = 'Archetype/Codegen/Projection/ExampleProjection/ExampleProjectionDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($dataAccessCode, 'findUserStats');
        $this->assertStringContainsString('->apply($sql)', $methodBlock);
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
