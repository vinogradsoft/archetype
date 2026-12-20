<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenEnumStrictCastIntegrationTest extends TestCase
{
    public function testEnumAndStrictCastsAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-resultmap-enum-strict-cast.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $constructorPath = 'Archetype/Codegen/Types/ExampleTypes/ExampleTypesObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);

        $code = $files[$constructorPath];

        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue(\$val_id, 'strict:int');",
            $code
        );
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue(\$val_status, 'enum:Archetype\\\\Codegen\\\\Types\\\\ExampleTypes\\\\UserStatus');",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
