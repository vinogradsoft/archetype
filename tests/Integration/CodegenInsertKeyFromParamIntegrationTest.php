<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenInsertKeyFromParamIntegrationTest extends TestCase
{
    public function testInsertKeyFromParamUsesArgumentInGeneratedMapper(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-keyfromparam-attr.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        $dataAccess = new GeneratedClassSource($files[$dataAccessPath], $mapping->symbols->dataAccess);
        $insert = $mapper->publicMethod('insertUser');

        self::assertStringContainsString('): string', $insert);
        self::assertStringContainsString('$this->dataAccess->insertUser($user, $username, $uuid)', $insert);
        self::assertStringContainsString('$value = $uuid;', $insert);
        self::assertStringContainsString('$cast = (string)$value;', $insert);
        $this->assertStringContainsString(
            '\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey($user, \'uuid\', $cast);',
            $insert
        );
        self::assertStringNotContainsString('lastInsertId', $insert);

        self::assertFalse($dataAccess->hasMethod('__selectKeyForInsertUser'));
        self::assertStringNotContainsString('__selectKeyForInsertUser(', $dataAccess->publicMethod('insertUser'));
    }
}
