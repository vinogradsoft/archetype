<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenHotPathIntegrationTest extends TestCase
{
    public function testSimpleStatementsGenerateStraightLineCode(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        foreach (['getUser', 'insertUser', 'renameUser', 'deleteUser'] as $method) {
            $block = $dataAccess->publicMethod($method);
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
        $path = ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user.xml');
        $mapping = (new MappingCompiler())->compileFile($path);
        $files = (new StubGenerator())->generate($mapping)->all();
        $dataAccess = new GeneratedClassSource($files['Archetype/E2E/User/UserDataAccess.php'], $mapping->symbols->dataAccess);
        $block = $dataAccess->publicMethod('updateUser');

        self::assertStringContainsString('WHERE id = :user__id', $block);
        self::assertStringContainsString('name = :user__name', $block);
        self::assertStringNotContainsString('replaceParamKeys', $block);
    }

    public function testStaticTrimWhereGenerateStraightLineCode(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-trim.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/Trim/ExampleTrim/ExampleTrimDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);

        foreach (['getUser', 'renameUser'] as $method) {
            $block = $dataAccess->publicMethod($method);
            $this->assertDoesNotMatchRegularExpression('/\\bif\\s*\\(/', $block);
            $this->assertDoesNotMatchRegularExpression('/\\bforeach\\s*\\(/', $block);
            $this->assertStringNotContainsString('normalizeSql', $block);
            $this->assertStringNotContainsString('applyWhere', $block);
            $this->assertStringNotContainsString('applySet', $block);
            $this->assertStringNotContainsString('applyTrim', $block);
        }
    }
}
