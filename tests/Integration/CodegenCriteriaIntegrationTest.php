<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenCriteriaIntegrationTest extends TestCase
{
    public function testCriteriaClassAndSelectWiringAreGenerated(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-criteria.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $criteriaPath = 'Archetype/Codegen/Criteria/ExampleCriteria/UserCriteria.php';
        $this->assertArrayHasKey($criteriaPath, $files);
        $criteriaCode = $files[$criteriaPath];
        $this->assertStringContainsString('final class UserCriteria', $criteriaCode);
        $this->assertStringContainsString('function whereIdEq', $criteriaCode);
        $this->assertStringContainsString('function whereEmailLike', $criteriaCode);
        $this->assertStringContainsString('function orderByEmailDesc', $criteriaCode);
        $this->assertStringContainsString('function limit', $criteriaCode);
        $this->assertStringContainsString('function offset', $criteriaCode);

        $dataAccessPath = 'Archetype/Codegen/Criteria/ExampleCriteria/ExampleCriteriaDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($dataAccessCode, 'findUsers');
        $this->assertStringContainsString('->apply($sql', $methodBlock);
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
