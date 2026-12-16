<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenHotPathIntegrationTest extends TestCase
{
    public function testSimpleStatementsGenerateStraightLineCode(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        foreach (['getUser', 'insertUser', 'renameUser', 'deleteUser'] as $method) {
            $block = $this->extractMethodBlock($code, $method);
            $this->assertDoesNotMatchRegularExpression('/\\bif\\s*\\(/', $block);
            $this->assertDoesNotMatchRegularExpression('/\\bforeach\\s*\\(/', $block);
            $this->assertStringNotContainsString('normalizeSql', $block);
            $this->assertStringNotContainsString('replaceParamKeys', $block);
            $this->assertStringNotContainsString('applySet', $block);
            $this->assertStringNotContainsString('applyWhere', $block);
            $this->assertStringNotContainsString('applyTrim', $block);
        }
    }

    public function testDynamicUpdateCompilesKnownPropertyNamesInEveryTextFragment(): void
    {
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-user.xml');
        $mapper = (new MapperXmlParser())->parseFile($path);
        $files = (new StubGenerator())->generate($mapper);
        $block = $this->extractMethodBlock($files['Archetype/E2E/User/UserDataAccess.php'], 'updateUser');

        self::assertStringContainsString('WHERE id = :user__id', $block);
        self::assertStringContainsString('name = :user__name', $block);
        self::assertStringNotContainsString('replaceParamKeys', $block);
    }

    public function testStaticTrimWhereGenerateStraightLineCode(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-trim.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/Trim/ExampleTrim/ExampleTrimDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $code = $files[$dataAccessPath];

        foreach (['getUser', 'renameUser'] as $method) {
            $block = $this->extractMethodBlock($code, $method);
            $this->assertDoesNotMatchRegularExpression('/\\bif\\s*\\(/', $block);
            $this->assertDoesNotMatchRegularExpression('/\\bforeach\\s*\\(/', $block);
            $this->assertStringNotContainsString('normalizeSql', $block);
            $this->assertStringNotContainsString('applyWhere', $block);
            $this->assertStringNotContainsString('applySet', $block);
            $this->assertStringNotContainsString('applyTrim', $block);
        }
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
