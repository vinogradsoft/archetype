<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenJtiIntegrationTest extends TestCase
{
    public function testJoinedTableCrudCallsAreOrdered(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-jti.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $mapperPath = 'Archetype/Codegen/Jti/ExampleJti/ExampleJtiMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapperCode = $files[$mapperPath];

        $insertBlock = $this->extractMethodBlock($mapperCode, 'insertDogGraph');
        $this->assertCallOrder($insertBlock, '$this->insertAnimal(', '$this->insertDog(');

        $updateBlock = $this->extractMethodBlock($mapperCode, 'updateDogSelf');
        $this->assertCallOrder($updateBlock, '$this->updateAnimal(', '$this->updateDog(');

        $deleteBlock = $this->extractMethodBlock($mapperCode, 'deleteDogGraph');
        $this->assertCallOrder($deleteBlock, '$this->deleteDog(', '$this->deleteAnimal(');
    }

    private function assertCallOrder(string $block, string $first, string $second): void
    {
        $this->assertStringContainsString($first, $block);
        $this->assertStringContainsString($second, $block);
        $firstPos = strpos($block, $first);
        $secondPos = strpos($block, $second);
        $this->assertNotFalse($firstPos);
        $this->assertNotFalse($secondPos);
        $this->assertLessThan($secondPos, $firstPos);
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
