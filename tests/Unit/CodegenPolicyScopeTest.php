<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenPolicyScopeTest extends TestCase
{
    public function testPolicyScopeParamMustExistInMethodSignature(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-policy-scope-invalid-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Unknown parameter 'scope' for policyScopeParam");

        $parser->parseFile($path);
    }

    public function testPolicyScopeParamMustImplementProviderInterface(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-policy-scope-invalid-type.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("policyScopeParam 'scope' must implement");

        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

