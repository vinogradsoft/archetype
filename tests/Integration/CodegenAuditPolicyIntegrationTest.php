<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenAuditPolicyIntegrationTest extends TestCase
{
    public function testAuditPolicyIsGeneratedForInsertAndUpdate(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-audit-policy.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/Policy/ExampleAudit/ExampleAuditDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccessCode = $files[$dataAccessPath];

        $insertUser = $this->extractMethodBlock($dataAccessCode, 'insertUser');
        $this->assertStringContainsString(
            'INSERT INTO users (id, email, created_at, updated_at, created_by, updated_by)',
            $insertUser
        );
        $this->assertStringContainsString(
            'VALUES (:id, :email, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, :actorId, :actorId)',
            $insertUser
        );
        $this->assertStringContainsString("\$bind['actorId'] = \$actorId;", $insertUser);

        $updateUser = $this->extractMethodBlock($dataAccessCode, 'updateUser');
        $this->assertStringContainsString(
            'UPDATE users SET email = :email, updated_at = CURRENT_TIMESTAMP, updated_by = :actorId WHERE id = :id',
            $updateUser
        );
        $this->assertStringContainsString("\$bind['actorId'] = \$actorId;", $updateUser);

        $updateUserDynamic = $this->extractMethodBlock($dataAccessCode, 'updateUserDynamic');
        $this->assertStringContainsString("appendSetAssignment(\$sql, 'updated_at = CURRENT_TIMESTAMP')", $updateUserDynamic);
        $this->assertStringContainsString("appendSetAssignment(\$sql, 'updated_by = :actorId')", $updateUserDynamic);
        $this->assertStringContainsString("\$bind['actorId'] = \$actorId;", $updateUserDynamic);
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
