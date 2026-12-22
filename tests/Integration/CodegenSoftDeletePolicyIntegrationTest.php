<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenSoftDeletePolicyIntegrationTest extends TestCase
{
    public function testSoftDeleteAndGlobalFilterAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        $findUsers = $dataAccess->publicMethod('findUsers');
        $this->assertStringContainsString('if ($withDeleted !== true)', $findUsers);
        $this->assertStringContainsString("appendWhereClause(\$sql, 'deleted_at IS NULL')", $findUsers);
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = 42')", $findUsers);

        $findUsersForTenant = $dataAccess->publicMethod('findUsersForTenant');
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = :tenantId')", $findUsersForTenant);
        $this->assertStringContainsString("'tenantId' => \$tenantId", $findUsersForTenant);
        $this->assertStringContainsString('if ($withDeleted !== true)', $findUsersForTenant);

        $findUsersForScope = $dataAccess->publicMethod('findUsersForScope');
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = :scope__tenantId')", $findUsersForScope);
        $this->assertStringContainsString("'scope__tenantId' => \$scope->tenantId", $findUsersForScope);
        $this->assertStringContainsString('if ($withDeleted !== true)', $findUsersForScope);

        $findUsersNoSoftDelete = $dataAccess->publicMethod('findUsersNoSoftDelete');
        $this->assertStringNotContainsString('appendWhereClause', $findUsersNoSoftDelete);
        $this->assertStringContainsString('FROM users WHERE tenant_id = 42 ORDER BY id', $findUsersNoSoftDelete);

        $findUsersNoGlobalFilter = $dataAccess->publicMethod('findUsersNoGlobalFilter');
        $this->assertStringNotContainsString('appendWhereClause', $findUsersNoGlobalFilter);
        $this->assertStringContainsString('FROM users WHERE deleted_at IS NULL ORDER BY id', $findUsersNoGlobalFilter);
    }
}
