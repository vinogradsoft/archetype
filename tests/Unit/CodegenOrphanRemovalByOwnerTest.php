<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenOrphanRemovalByOwnerTest extends TestCase
{
    public function testOrphanRemovalByOwnerRejectsChildParams(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/ownership/orphan-removal-by-owner-invalid.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('orphanRemovalByOwner statement');

        $parser->validateFile($path);
    }

    public function testOrphanRemovalByOwnerRejectsUnsupportedScalarParam(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/ownership/orphan-removal-by-owner-unsupported-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("unsupported parameter 'tenantId'");

        $parser->validateFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
