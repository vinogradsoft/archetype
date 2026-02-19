<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenDynamicForeachIntegrationTest extends TestCase
{
    public function testForeachGeneratesRuntimeLoop(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('applyTrim', $code);
        $this->assertStringContainsString('foreach', $code);
        $this->assertStringContainsString('SqlHelper::replaceParamKeys', $code);
        $this->assertStringContainsString("__foreach_local_", $code);
        $this->assertStringContainsString("Dynamic foreach bind key collision", $code);
    }

    public function testForeachMapGeneratesKeyValueLoop(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach-map.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('as $userId => $status', $code);
        $this->assertStringContainsString('1=0', $code);
    }

    public function testForeachEmptyBindIsGenerated(): void
    {
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach-empty-binds.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $files = $generator->generate($mapper);

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];
        $this->assertStringContainsString('(:fallbackId)', $code);
        $this->assertStringContainsString("['fallbackId'] = \$fallbackId", $code);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
