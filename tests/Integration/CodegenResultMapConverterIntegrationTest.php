<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenResultMapConverterIntegrationTest extends TestCase
{
    public function testResultMapConverterAndCastAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-resultmap-converter.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $constructorPath = 'Archetype/Codegen/User/ExampleResultMap/ExampleResultMapObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);

        $code = $files[$constructorPath];

        $this->assertStringContainsString('if ($val_uuid !== null) {', $code);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::convertValue('Archetype\\\\Codegen\\\\User\\\\ExampleResultMap\\\\UuidConverter', \$val_uuid);",
            $code
        );
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::castValue(\$val_active, 'bool');",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
