<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenPolicyScopeIntegrationTest extends TestCase
{
    public function testPolicyScopeAndKeysetAreAppliedInGeneratedDataAccess(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-policy-scope-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Policy/ExamplePolicyScope/ExamplePolicyScopeDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $methodBlock = $this->extractMethodBlock($code, 'findVisiblePosts');
        $this->assertStringContainsString("appendWhereClause(\$sql, 'status = \\'published\\'')", $methodBlock);
        $this->assertStringContainsString('$__policyScope = $scope->providePolicyScope();', $methodBlock);
        $this->assertStringContainsString('appendWhereClause($sql, $__policyWhere)', $methodBlock);
        $this->assertStringContainsString('foreach ($__policyBind as $__k => $__v)', $methodBlock);
        $this->assertStringContainsString('$paginationResult = $page->apply($sql, $bind);', $methodBlock);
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

