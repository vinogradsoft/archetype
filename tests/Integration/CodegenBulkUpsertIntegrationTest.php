<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenBulkUpsertIntegrationTest extends TestCase
{
    public function testBulkAndUpsertCodeIsGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-bulk-upsert.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Bulk/ExampleBulk/ExampleBulkDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        $upsertPgBlock = $this->extractMethodBlock($code, 'upsertUserPg');
        $this->assertStringContainsString('ON CONFLICT (id) DO UPDATE SET email = EXCLUDED.email, name = EXCLUDED.name', $upsertPgBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_UPSERT', $upsertPgBlock);

        $upsertMySqlBlock = $this->extractMethodBlock($code, 'upsertUserMySql');
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE email = VALUES(email), name = VALUES(name)', $upsertMySqlBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_UPSERT', $upsertMySqlBlock);

        $updateBulkBlock = $this->extractMethodBlock($code, 'updateUsersBulk');
        $this->assertStringContainsString('foreach ($users as $__bulkItem)', $updateBulkBlock);
        $this->assertStringContainsString("'tenantId' => \$tenantId", $updateBulkBlock);
        $this->assertStringContainsString("PropertyAccessHelper::readProperty(\$__bulkItem, 'email',", $updateBulkBlock);
        $this->assertStringContainsString("PropertyAccessHelper::readProperty(\$__bulkItem, 'id',", $updateBulkBlock);
        $this->assertStringContainsString('$__totalRowCount', $updateBulkBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_BULK', $updateBulkBlock);

        $deleteBulkBlock = $this->extractMethodBlock($code, 'deleteUsersBulk');
        $this->assertStringContainsString('foreach ($users as $__bulkItem)', $deleteBulkBlock);
        $this->assertStringContainsString("PropertyAccessHelper::readProperty(\$__bulkItem, 'id',", $deleteBulkBlock);
        $this->assertStringContainsString('ProviderCapabilities::FEATURE_BULK', $deleteBulkBlock);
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
