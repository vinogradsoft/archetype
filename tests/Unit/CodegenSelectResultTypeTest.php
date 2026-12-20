<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenSelectResultTypeTest extends TestCase
{
    public function testSelectResultTypeGeneratesScalarMapping(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-scalar.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $statement = $mapping->mapper->getStatement('countUsers');
        $this->assertNotNull($statement);
        $this->assertSame('int', $statement->select?->resultType);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $code = $files[$mapperPath];
        $this->assertStringContainsString('function countUsers', $code);
        $this->assertStringContainsString('reset($row)', $code);
        $this->assertStringContainsString('(int)($value)', $code);
        $this->assertStringContainsString('function listUserIds', $code);
        $this->assertStringContainsString('foreach ($data as $row)', $code);
    }

    public function testSelectResultTypeArrayReturnsRawRows(): void
    {
        $compiler = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-raw.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $statement = $mapping->mapper->getStatement('listUsers');
        $this->assertNotNull($statement);
        $this->assertSame('array', $statement->select?->resultType);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $code = $files[$mapperPath];
        $this->assertStringContainsString('function listUsers', $code);
        $this->assertStringContainsString('return $this->dataAccess->listUsers', $code);
    }

    public function testSelectResultTypeMismatchFails(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/select/select-resulttype-mismatch.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectResultTypeWithResultMapFails(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/select/select-resulttype-with-resultmap.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectResultTypeInvalidFails(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/select/select-resulttype-invalid.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectResultTypeArrayWithScalarReturnFails(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/select/select-resulttype-array-invalid-return.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
