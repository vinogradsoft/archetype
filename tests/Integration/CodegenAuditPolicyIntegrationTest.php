<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenAuditPolicyIntegrationTest extends TestCase
{
    public function testAuditPolicyIsGeneratedForInsertAndUpdate(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-audit-policy.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleAudit/ExampleAuditDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        $insertUser = $dataAccess->publicMethod('insertUser');
        $this->assertStringContainsString(
            'INSERT INTO users (id, email, created_at, updated_at, created_by, updated_by)',
            $insertUser
        );
        $this->assertStringContainsString(
            'VALUES (:id, :email, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :actorId, :actorId)',
            $insertUser
        );
        $this->assertStringContainsString("'actorId' => \$actorId", $insertUser);

        $updateUser = $dataAccess->publicMethod('updateUser');
        $this->assertStringContainsString(
            'UPDATE users SET email = :email, updated_at = CURRENT_TIMESTAMP, updated_by = :actorId WHERE id = :id',
            $updateUser
        );
        $this->assertStringContainsString("'actorId' => \$actorId", $updateUser);

        $updateUserDynamic = $dataAccess->publicMethod('updateUserDynamic');
        $this->assertStringContainsString("appendSetAssignment(\$sql, 'updated_at = CURRENT_TIMESTAMP')", $updateUserDynamic);
        $this->assertStringContainsString("appendSetAssignment(\$sql, 'updated_by = :actorId')", $updateUserDynamic);
        $this->assertStringContainsString("\$bind['actorId'] = \$actorId;", $updateUserDynamic);
    }
}
