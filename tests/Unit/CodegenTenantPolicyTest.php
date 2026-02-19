<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenTenantPolicyTest extends TestCase
{
    public function testTenantParamMustExistInInterface(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-tenant-policy-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Unknown parameter 'tenantId' for tenantParam");

        $parser->parseFile($path);
    }

    public function testTenantParamMustBeScalar(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-tenant-policy-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("tenantParam 'tenantId' must be scalar");

        $parser->parseFile($path);
    }

    public function testTenantConfigMustBeComplete(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-tenant-policy-invalid-config.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('tenantColumn and tenantParam must be configured together');

        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
