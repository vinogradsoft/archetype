<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenAuditPolicyTest extends TestCase
{
    public function testAuditActorParamMustExistInInterface(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-audit-policy-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown parameter 'actorId' for auditActorParam");

        $parser->validateFile($path);
    }

    public function testAuditActorParamMustBeScalar(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-audit-policy-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("auditActorParam 'actorId' must be scalar");

        $parser->validateFile($path);
    }

    public function testAuditByColumnsRequireActorParamConfig(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-audit-policy-invalid-config.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('auditActorParam is required');

        $parser->validateFile($path);
    }
}
