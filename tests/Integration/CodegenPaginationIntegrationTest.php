<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenPaginationIntegrationTest extends TestCase
{
    public function testPaginationClassAndSelectWiringAreGenerated(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-pagination.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $paginationPath = 'Archetype/Codegen/Pagination/ExamplePagination/UserPage.php';
        $this->assertArrayHasKey($paginationPath, $files);
        $paginationCode = $files[$paginationPath];
        $this->assertStringContainsString('final class UserPage', $paginationCode);
        $this->assertStringContainsString('function page', $paginationCode);
        $this->assertStringContainsString('function limit', $paginationCode);
        $this->assertStringContainsString('function offset', $paginationCode);
        $this->assertStringContainsString('function apply', $paginationCode);

        $dataAccessPath = 'Archetype/Codegen/Pagination/ExamplePagination/ExamplePaginationDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($dataAccessCode, 'findUsers');
        $this->assertStringContainsString('->apply($sql,', $methodBlock);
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
