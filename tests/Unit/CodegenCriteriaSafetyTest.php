<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenCriteriaSafetyTest extends TestCase
{
    public function testCriteriaUsesBindValuesAndAllowlistedOperators(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-criteria.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapper);

        $criteriaPath = 'Archetype/Codegen/Criteria/ExampleCriteria/UserCriteria.php';
        $this->assertArrayHasKey($criteriaPath, $files);

        $code = $files[$criteriaPath];

        // ORDER BY is fixed (metadata-derived), not user-provided text.
        $this->assertStringContainsString("public function orderByEmailAsc(): self", $code);
        $this->assertStringContainsString("['column' => 'email', 'dir' => 'ASC']", $code);

        // LIMIT/OFFSET are int-only in generated API (strict_types=1).
        $this->assertStringContainsString('public function limit(int $limit): self', $code);
        $this->assertStringContainsString('public function offset(int $offset): self', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendLimitClause($sql, $limit)', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendOffsetClause($sql, $offset)', $code);

        // IN list expands to placeholders and bind values; empty IN is safe (returns no rows).
        $this->assertStringContainsString("\$clauses[] = '1=0';", $code);
        $this->assertStringContainsString("\$placeholders[] = ':' . \$param;", $code);
        $this->assertStringContainsString("\$bind[\$param] = \$value;", $code);
        $this->assertStringContainsString(' IN (', $code);

        // SQL clause stitching uses top-level aware helper methods.
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendWhereClause(', $code);
        $this->assertStringContainsString('\\Archetype\\Codegen\\Runtime\\SqlHelper::appendOrderByClauses($sql, $parts)', $code);

        // LIKE uses bind placeholders (no string concat of user input into SQL).
        $this->assertStringContainsString("'like' => 'LIKE'", $code);
        $this->assertStringContainsString("\$clauses[] = \"\\{\$column} {\$operator} :{\$param}\";", $code);

        // Defense-in-depth: unknown operator is rejected explicitly.
        $this->assertStringContainsString(
            "default => throw new \\RuntimeException('Unsupported criteria op: ' . \$op)",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
