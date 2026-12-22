<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenTenantPolicyTest extends TestCase
{
    public function testTenantParamMustExistInInterface(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-tenant-policy-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown parameter 'tenantId' for tenantParam");

        $parser->validateFile($path);
    }

    public function testTenantParamMustBeScalar(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-tenant-policy-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("tenantParam 'tenantId' must be scalar");

        $parser->validateFile($path);
    }

    public function testTenantConfigMustBeComplete(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-tenant-policy-invalid-config.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('tenantColumn and tenantParam must be configured together');

        $parser->validateFile($path);
    }
}
