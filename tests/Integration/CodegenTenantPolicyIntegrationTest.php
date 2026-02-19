<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenTenantPolicyIntegrationTest extends TestCase
{
    public function testTenantPolicyIsGeneratedForCrudAndCanBeDisabledPerStatement(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-tenant-policy.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleTenant/ExampleTenantDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];

        $findUsers = $this->extractMethodBlock($dataAccessCode, 'findUsers');
        $this->assertStringContainsString(
            'SELECT id, email FROM users WHERE tenant_id = :tenantId ORDER BY id',
            $findUsers
        );
        $this->assertStringContainsString("\$bind['tenantId'] = \$tenantId;", $findUsers);

        $findUsersNoTenant = $this->extractMethodBlock($dataAccessCode, 'findUsersNoTenant');
        $this->assertStringNotContainsString('tenant_id = :tenantId', $findUsersNoTenant);
        $this->assertStringNotContainsString("\$bind['tenantId'] = \$tenantId;", $findUsersNoTenant);

        $insertUser = $this->extractMethodBlock($dataAccessCode, 'insertUser');
        $this->assertStringContainsString(
            'INSERT INTO users (id, email, tenant_id) VALUES (:id, :email, :tenantId)',
            $insertUser
        );
        $this->assertStringContainsString("\$bind['tenantId'] = \$tenantId;", $insertUser);

        $renameUser = $this->extractMethodBlock($dataAccessCode, 'renameUser');
        $this->assertStringContainsString(
            'UPDATE users SET email = :email WHERE id = :id AND tenant_id = :tenantId',
            $renameUser
        );
        $this->assertStringContainsString("\$bind['tenantId'] = \$tenantId;", $renameUser);

        $deleteUser = $this->extractMethodBlock($dataAccessCode, 'deleteUser');
        $this->assertStringContainsString(
            'DELETE FROM users WHERE id = :id AND tenant_id = :tenantId',
            $deleteUser
        );
        $this->assertStringContainsString("\$bind['tenantId'] = \$tenantId;", $deleteUser);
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
