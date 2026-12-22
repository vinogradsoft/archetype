<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenSecretPolicyTest extends TestCase
{
    public function testSecretFieldRequiresMapperSecretConverterWhenFieldConverterIsMissing(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-secret-policy-invalid-no-converter.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('secret="true" requires mapper secretConverter');

        $parser->validateFile($path);
    }
}
