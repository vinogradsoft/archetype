<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenConstructorIntegrationTest extends TestCase
{
    public function testConstructorAutoBuildsWithNew(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-constructor.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $objectConstructorPath = 'Archetype/Codegen/User/ExampleConstructor/ExampleConstructorObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);

        $code = $files[$objectConstructorPath];

        $this->assertStringContainsString('private static ?\\Closure $builderUser = null;', $code);
        $this->assertStringContainsString('return ($this->builderUser())($row, $prefix);', $code);
        $this->assertStringContainsString('new \\Archetype\\Codegen\\User\\ExampleConstructor\\User($valId, $valName);', $code);
        $this->assertStringContainsString(
            "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey(\$obj, 'email', \$valEmail);",
            $code
        );
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
