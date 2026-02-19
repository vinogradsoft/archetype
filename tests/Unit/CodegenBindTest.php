<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenBindTest extends TestCase
{
    public function testBindIsParsedAndMakesDynamic(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-bind.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $statement = $mapper->getStatement('findUsers');

        $this->assertNotNull($statement);
        $this->assertTrue($statement->isDynamic());
        $this->assertSame(['pattern'], $statement->getBindNames());
        $this->assertSame(['username'], $statement->getBindParams());

        $generator = new StubGenerator();
        $files = $generator->generate($mapper);
        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($path, $files);
        $this->assertStringContainsString("\$pattern = '%' . \$username . '%';", $files[$path]);
    }

    public function testBindFunctionsAndReferenceGenerateCode(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-bind-functions.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapper);
        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($path, $files);
        $code = $files[$path];
        $posBase = strpos($code, "\$base = trim(\$username);");
        $posPattern = strpos($code, "\$pattern = '%' . strtoupper(\$base) . '%';");

        $this->assertNotFalse($posBase);
        $this->assertNotFalse($posPattern);
        $this->assertTrue($posBase < $posPattern);
    }

    public function testForeachLocalParamRewriteUsesSqlHelperInsteadOfRegex(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-foreach.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapper);
        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($path, $files);
        $code = $files[$path];

        $this->assertMatchesRegularExpression(
            '/SqlHelper::replaceParamKeys\\(\\$sql\\d+, \\[\'id\' => \\$key\\d+\\]\\);/',
            $code
        );
        $this->assertStringContainsString("'__foreach_local_id_' . \$__i2 . '_2';", $code);
        $this->assertStringContainsString("str_starts_with(\$k, '__foreach_local_')", $code);
        $this->assertStringContainsString("Dynamic foreach bind key collision", $code);
        $this->assertStringNotContainsString("preg_replace('/:id", $code);
    }

    public function testBindInvalidNameFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/bind/bind-invalid-name.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testBindUnknownParamFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/bind/bind-unknown-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testBindNameCollisionFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/bind/bind-name-collision.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testBindForwardReferenceFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/bind/bind-forward-reference.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    public function testBindDuplicateFails(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/bind/bind-duplicate.xml');

        $this->assertFileExists($path);
        $this->expectException(MapperParseException::class);
        $parser->parseFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
