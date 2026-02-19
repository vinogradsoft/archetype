<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenAuditPolicyTest extends TestCase
{
    public function testAuditActorParamMustExistInInterface(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-audit-policy-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Unknown parameter 'actorId' for auditActorParam");

        $parser->parseFile($path);
    }

    public function testAuditActorParamMustBeScalar(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-audit-policy-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("auditActorParam 'actorId' must be scalar");

        $parser->parseFile($path);
    }

    public function testAuditByColumnsRequireActorParamConfig(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-audit-policy-invalid-config.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('auditActorParam is required');

        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
