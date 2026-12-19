<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Pagination\ExamplePagination\UserPage;
use PHPUnit\Framework\TestCase;

final class CodegenPaginationSafetyTest extends TestCase
{
    public function testOverflowDoesNotPartiallyChangeThePage(): void
    {
        $mapping = (new MappingCompiler())->compileFile($this->rootPath('tests/fixtures/xml/codegen/codegen-pagination.xml'));
        foreach ((new StubGenerator())->write($mapping, $this->rootPath('var/generated')) as $file) {
            require_once $file;
        }
        $page = (new UserPage())->page(2, 10);
        try {
            $page->page(PHP_INT_MAX, 2);
            self::fail('Expected an out-of-range offset');
        } catch (\OutOfRangeException $e) {
            self::assertStringContainsString('offset', $e->getMessage());
        }
        self::assertSame('SELECT id FROM posts LIMIT 10 OFFSET 10', $page->apply('SELECT id FROM posts')['sql']);
    }

    public function testOffsetPaginationUsesIntLimitOffset(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-pagination.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping);

        $paginationPath = 'Archetype/Codegen/Pagination/ExamplePagination/UserPage.php';
        $this->assertArrayHasKey($paginationPath, $files);

        $code = $files[$paginationPath];

        $this->assertStringContainsString('public function limit(int $limit): self', $code);
        $this->assertStringContainsString('public function offset(int $offset): self', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlClauses::appendLimitClause($sql, $this->limit, $dialect)', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlClauses::appendOffsetClause($sql, $this->offset, $dialect)', $code);
    }

    public function testKeysetPaginationUsesBindValuesForCursor(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping);

        $paginationPath = 'Archetype/Codegen/Pagination/ExampleKeyset/UserKeyset.php';
        $this->assertArrayHasKey($paginationPath, $files);

        $code = $files[$paginationPath];

        // Keyset cursor comparisons must use placeholders, not string concat.
        $this->assertStringContainsString("'created_at < :' . \$param;", $code);
        $this->assertStringContainsString("\$bind[\$param] = \$this->cursor[", $code);

        // ORDER BY columns/dirs are metadata-derived.
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlClauses::appendOrderByClauses($sql, [', $code);
        $this->assertStringContainsString("'created_at DESC'", $code);
        $this->assertStringContainsString("'id DESC'", $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlClauses::appendWhereClause($sql, implode(', $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
