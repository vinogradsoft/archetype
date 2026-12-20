<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class CodegenInsertKeyFromParamIntegrationTest extends TestCase
{
    public function testInsertKeyFromParamUsesArgumentInGeneratedMapper(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-keyfromparam-attr.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $mapperPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyMapper.php';
        $dataAccessPath = 'Archetype/Codegen/User/ExampleUserKey/ExampleUserKeyDataAccess.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $this->assertArrayHasKey($dataAccessPath, $files);

        $mapperCode = $files[$mapperPath];
        $dataAccessCode = $files[$dataAccessPath];

        $this->assertStringContainsString('function insertUser', $mapperCode);
        $this->assertStringContainsString(': string', $mapperCode);
        $this->assertStringContainsString('$this->dataAccess->insertUser', $mapperCode);
        $this->assertStringContainsString('$value = $uuid;', $mapperCode);
        $this->assertStringContainsString('$cast = (string)$value;', $mapperCode);
        $this->assertStringContainsString(
            '\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey($user, \'uuid\', $cast);',
            $mapperCode
        );
        $this->assertStringNotContainsString('lastInsertId', $mapperCode);

        $this->assertStringNotContainsString('__selectKeyForInsertUser', $dataAccessCode);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
