<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenResultMapConverterIntegrationTest extends TestCase
{
    public function testResultMapConverterAndCastAreGenerated(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-resultmap-converter.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $constructorPath = 'Archetype/Codegen/User/ExampleResultMap/ExampleResultMapObjectConstructor.php';
        $this->assertArrayHasKey($constructorPath, $files);

        $source = new GeneratedClassSource($files[$constructorPath], $mapping->symbols->objectConstructor);
        $code = $source->privateMethod('hydratorUser');

        $this->assertStringContainsString('if ($val_uuid !== null) {', $code);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\ResultMapHelper::convertValue('Archetype\\\\Codegen\\\\User\\\\ExampleResultMap\\\\UuidConverter', \$val_uuid);",
            $code
        );
        self::assertStringContainsString('$val_active = (bool)($val_active);', $code);
    }
}
