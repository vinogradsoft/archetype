<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Pagination\ExamplePagination\UserPage;
use Archetype\Codegen\Php\GeneratedNames;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenPaginationSafetyTest extends TestCase
{
    public function testOverflowDoesNotPartiallyChangeThePage(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination.xml'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();

        $paginationPath = 'Archetype/Codegen/Pagination/ExamplePagination/UserPage.php';
        $this->assertArrayHasKey($paginationPath, $files);

        $class = GeneratedNames::queryClass($mapping->mapper->getNamespace(), 'UserPage');
        $page = new GeneratedClassSource($files[$paginationPath], $class);
        self::assertStringStartsWith('public function limit(int $limit): self', $page->publicMethod('limit'));
        self::assertStringStartsWith('public function offset(int $offset): self', $page->publicMethod('offset'));
        $apply = $page->publicMethod('apply');
        self::assertStringContainsString(
            '\\Archetype\\Sql\\SqlClauses::appendPageBounds($sql, $this->limit, $this->offset, $dialect)', $apply,
        );
        self::assertSame(1, substr_count($apply, '::appendPageBounds('));
    }

    public function testKeysetPaginationUsesBindValuesForCursor(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-pagination-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();

        $paginationPath = 'Archetype/Codegen/Pagination/ExampleKeyset/UserKeyset.php';
        $this->assertArrayHasKey($paginationPath, $files);

        $class = GeneratedNames::queryClass($mapping->mapper->getNamespace(), 'UserKeyset');
        $page = new GeneratedClassSource($files[$paginationPath], $class);
        $apply = $page->publicMethod('apply');

        // Cursor values go through bindings even when a placeholder name is already in use.
        self::assertStringContainsString("created_at < :' . \$param", $apply);
        self::assertStringContainsString("created_at = :' . \$param", $apply);
        self::assertStringContainsString("id < :' . \$param", $apply);
        self::assertSame(3, substr_count($apply, 'SqlParameters::availableParamName('));
        self::assertSame(3, substr_count($apply, '$bind[$param] = $this->cursor['));

        self::assertStringContainsString(
            "SqlClauses::applyKeyset(\$sql, \$predicate, 'created_at DESC, id DESC', \$this->limit, \$dialect)",
            $apply,
        );
    }
}
