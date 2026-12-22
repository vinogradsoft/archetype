<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenBulkUpsertIntegrationTest extends TestCase
{
    public function testBulkAndUpsertCodeIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-bulk-upsert.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Bulk/ExampleBulk/ExampleBulkDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        $upsertPgBlock = $dataAccess->publicMethod('upsertUserPg');
        $this->assertStringContainsString('ON CONFLICT (id) DO UPDATE SET email = EXCLUDED.email, name = EXCLUDED.name', $upsertPgBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_UPSERT', $upsertPgBlock);

        $upsertMySqlBlock = $dataAccess->publicMethod('upsertUserMySql');
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE email = VALUES(email), name = VALUES(name)', $upsertMySqlBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_UPSERT', $upsertMySqlBlock);

        $updateBulkBlock = $dataAccess->publicMethod('updateUsersBulk');
        $this->assertStringContainsString('foreach ($users as $__bulkItem)', $updateBulkBlock);
        $this->assertStringContainsString("'tenantId' => \$tenantId", $updateBulkBlock);
        $this->assertStringContainsString("PropertyAccessHelper::readProperty(\$__bulkItem, 'email',", $updateBulkBlock);
        $this->assertStringContainsString("PropertyAccessHelper::readProperty(\$__bulkItem, 'id',", $updateBulkBlock);
        $this->assertStringContainsString('$__totalRowCount', $updateBulkBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_BULK', $updateBulkBlock);

        $deleteBulkBlock = $dataAccess->publicMethod('deleteUsersBulk');
        $this->assertStringContainsString('foreach ($users as $__bulkItem)', $deleteBulkBlock);
        $this->assertStringContainsString("PropertyAccessHelper::readProperty(\$__bulkItem, 'id',", $deleteBulkBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_BULK', $deleteBulkBlock);
    }
}
