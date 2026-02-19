<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenStiIntegrationTest extends TestCase
{
    public function testDiscriminatorRoutesAndIdentityTypeUsesBase(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-sti.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $objectConstructorPath = 'Archetype/Codegen/Sti/ExampleSti/ExampleStiObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);
        $constructorCode = $files[$objectConstructorPath];

        $block = $this->extractMethodBlock($constructorCode, 'buildForAnimal');
        $this->assertStringContainsString("if (\$__disc === 'dog') {", $block);
        $this->assertStringContainsString('return $this->buildForDog(', $block);
        $this->assertStringContainsString("if (\$__disc === 'cat') {", $block);
        $this->assertStringContainsString('return $this->buildForCat(', $block);

        $mapperPath = 'Archetype/Codegen/Sti/ExampleSti/ExampleStiMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $attachDog = $this->extractMethodBlock($mapperCode, 'attachDog');
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\Sti\\\\ExampleSti\\\\Animal'", $attachDog);

        $attachCat = $this->extractMethodBlock($mapperCode, 'attachCat');
        $this->assertStringContainsString("'Archetype\\\\Codegen\\\\Sti\\\\ExampleSti\\\\Animal'", $attachCat);
    }

    private function extractMethodBlock(string $code, string $method): string
    {
        $needle = "public function {$method}";
        $start = strpos($code, $needle);
        if ($start === false) {
            $this->fail("Method not found: {$method}");
        }
        $next = strpos($code, "\n    public function ", $start + strlen($needle));
        if ($next === false) {
            return substr($code, $start);
        }
        return substr($code, $start, $next - $start);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
