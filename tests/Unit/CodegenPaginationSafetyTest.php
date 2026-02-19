<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenPaginationSafetyTest extends TestCase
{
    public function testOffsetPaginationUsesIntLimitOffset(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-pagination.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapper);

        $paginationPath = 'Archetype/Codegen/Pagination/ExamplePagination/UserPage.php';
        $this->assertArrayHasKey($paginationPath, $files);

        $code = $files[$paginationPath];

        $this->assertStringContainsString('public function limit(int $limit): self', $code);
        $this->assertStringContainsString('public function offset(int $offset): self', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause($sql, $limit)', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendOffsetClause($sql, $offset)', $code);
    }

    public function testKeysetPaginationUsesBindValuesForCursor(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapper);

        $paginationPath = 'Archetype/Codegen/Pagination/ExampleKeyset/UserKeyset.php';
        $this->assertArrayHasKey($paginationPath, $files);

        $code = $files[$paginationPath];

        // Keyset cursor comparisons must use placeholders, not string concat.
        $this->assertStringContainsString(" . ' :' . \$param;", $code);
        $this->assertStringContainsString("\$bind[\$param] = \$this->cursor[", $code);

        // ORDER BY columns/dirs are metadata-derived.
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendOrderByClauses($sql, $orders)', $code);
        $this->assertStringContainsString("'created_at' . ' ' . 'DESC'", $code);
        $this->assertStringContainsString("'id' . ' ' . 'DESC'", $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause($sql, $clause)', $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
