<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Php\GeneratedNames;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenCriteriaSafetyTest extends TestCase
{
    public function testCriteriaUsesBindValuesAndAllowlistedOperators(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-criteria.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();

        $criteriaPath = 'Archetype/Codegen/Criteria/ExampleCriteria/UserCriteria.php';
        $this->assertArrayHasKey($criteriaPath, $files);

        $class = GeneratedNames::queryClass($mapping->mapper->getNamespace(), 'UserCriteria');
        $criteria = new GeneratedClassSource($files[$criteriaPath], $class);
        $order = $criteria->publicMethod('orderByEmailAsc');
        self::assertStringStartsWith('public function orderByEmailAsc(): self', $order);
        self::assertStringContainsString("'email ASC'", $order);

        self::assertStringStartsWith('public function limit(int $limit): self', $criteria->publicMethod('limit'));
        self::assertStringStartsWith('public function offset(int $offset): self', $criteria->publicMethod('offset'));
        $apply = $criteria->publicMethod('apply');
        self::assertStringContainsString(
            '\\Archetype\\Sql\\SqlClauses::appendPageBounds($sql, $this->limit, $this->offset, $dialect)', $apply,
        );
        self::assertSame(1, substr_count($apply, '::appendPageBounds('));

        // IN list expands to placeholders and bind values; empty IN is safe (returns no rows).
        self::assertStringContainsString("\$clauses[] = '1=0';", $apply);
        self::assertStringContainsString("\$placeholders[] = ':' . \$param;", $apply);
        self::assertStringContainsString("\$bind[\$param] = \$value;", $apply);
        self::assertStringContainsString(' IN (', $apply);

        // SQL clause stitching uses top-level aware helper methods.
        self::assertStringContainsString('\\Archetype\\Sql\\SqlClauses::appendWhereClause(', $apply);
        self::assertStringContainsString('\\Archetype\\Sql\\SqlClauses::appendOrderByClauses($sql, $this->orders, $dialect)', $apply);

        // LIKE uses bind placeholders (no string concat of user input into SQL).
        self::assertStringContainsString("'like' => 'LIKE'", $apply);

        // Defense-in-depth: unknown operator is rejected explicitly.
        $this->assertStringContainsString(
            "default => throw new \\RuntimeException('Unsupported criteria op: ' . \$op)",
            $apply
        );
    }
}
