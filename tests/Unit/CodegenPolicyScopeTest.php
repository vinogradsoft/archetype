<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenPolicyScopeTest extends TestCase
{
    public function testPolicyScopeParamMustExistInMethodSignature(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-policy-scope-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown parameter 'scope' for policyScopeParam");

        $parser->validateFile($path);
    }

    public function testPolicyScopeParamMustImplementProviderInterface(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-policy-scope-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("policyScopeParam 'scope' must implement");

        $parser->validateFile($path);
    }
}

