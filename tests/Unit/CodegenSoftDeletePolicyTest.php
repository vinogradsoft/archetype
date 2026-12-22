<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenSoftDeletePolicyTest extends TestCase
{
    public function testWithDeletedParamMustBeBool(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-soft-delete-policy-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("withDeletedParam 'withDeleted' must be bool");

        $parser->validateFile($path);
    }

    public function testGlobalFilterRejectsNestedPlaceholder(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-soft-delete-policy-invalid-nested-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Property path is too deep');

        $parser->validateFile($path);
    }
}
