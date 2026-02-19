<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSoftDeletePolicyIntegrationTest extends TestCase
{
    public function testSoftDeleteAndGlobalFilterAreGenerated(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-soft-delete-policy.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleSoftDelete/ExampleSoftDeleteDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];

        $findUsers = $this->extractMethodBlock($dataAccessCode, 'findUsers');
        $this->assertStringContainsString('if ($withDeleted !== true)', $findUsers);
        $this->assertStringContainsString("appendWhereClause(\$sql, 'deleted_at IS NULL')", $findUsers);
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = 42')", $findUsers);

        $findUsersForTenant = $this->extractMethodBlock($dataAccessCode, 'findUsersForTenant');
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = :tenantId')", $findUsersForTenant);
        $this->assertStringContainsString("'tenantId' => \$tenantId", $findUsersForTenant);
        $this->assertStringContainsString('if ($withDeleted !== true)', $findUsersForTenant);

        $findUsersForScope = $this->extractMethodBlock($dataAccessCode, 'findUsersForScope');
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = :scope__tenantId')", $findUsersForScope);
        $this->assertStringContainsString("'scope__tenantId' => \$scope->tenantId", $findUsersForScope);
        $this->assertStringContainsString('if ($withDeleted !== true)', $findUsersForScope);

        $findUsersNoSoftDelete = $this->extractMethodBlock($dataAccessCode, 'findUsersNoSoftDelete');
        $this->assertStringNotContainsString("appendWhereClause(\$sql, 'deleted_at IS NULL')", $findUsersNoSoftDelete);
        $this->assertStringContainsString("appendWhereClause(\$sql, 'tenant_id = 42')", $findUsersNoSoftDelete);

        $findUsersNoGlobalFilter = $this->extractMethodBlock($dataAccessCode, 'findUsersNoGlobalFilter');
        $this->assertStringContainsString("appendWhereClause(\$sql, 'deleted_at IS NULL')", $findUsersNoGlobalFilter);
        $this->assertStringNotContainsString("appendWhereClause(\$sql, 'tenant_id = 42')", $findUsersNoGlobalFilter);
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
