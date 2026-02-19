<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenSoftDeletePolicyTest extends TestCase
{
    public function testWithDeletedParamMustBeBool(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-soft-delete-policy-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("withDeletedParam 'withDeleted' must be bool");

        $parser->parseFile($path);
    }

    public function testGlobalFilterRejectsNestedPlaceholder(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-soft-delete-policy-invalid-nested-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Property path is too deep');

        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
