<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenPolicyScopeIntegrationTest extends TestCase
{
    public function testPolicyScopeAndKeysetAreAppliedInGeneratedDataAccess(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-policy-scope-keyset.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Policy/ExamplePolicyScope/ExamplePolicyScopeDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $methodBlock = $dataAccess->publicMethod('findVisiblePosts');
        $this->assertStringContainsString("FROM posts WHERE status = 'published'", $methodBlock);
        $this->assertSame(1, substr_count($methodBlock, 'appendWhereClause('));
        $this->assertStringContainsString('$__policyScope = $scope->providePolicyScope();', $methodBlock);
        $this->assertStringContainsString('appendWhereClause($sql, $__policyWhere, dialect: $__syntax)', $methodBlock);
        $this->assertStringContainsString('foreach ($__policyBind as $__k => $__v)', $methodBlock);
        $this->assertStringContainsString('$paginationResult = $page->apply($sql, $bind, dialect: $__syntax);', $methodBlock);
    }
}

