<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenConstructorExplicitIntegrationTest extends TestCase
{
    public function testConstructorExplicitBuildsWithArgsOrder(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-constructor-explicit.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $objectConstructorPath = 'Archetype/Codegen/User/ExampleConstructorExplicit/ExampleConstructorExplicitObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);

        $code = $files[$objectConstructorPath];

        $this->assertStringContainsString('private static ?\\Closure $builderUser = null;', $code);
        $this->assertStringContainsString('new \\Archetype\\Codegen\\User\\ExampleConstructorExplicit\\User($val_id, $val_email);', $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
