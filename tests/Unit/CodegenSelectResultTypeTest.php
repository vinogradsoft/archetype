<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenSelectResultTypeTest extends TestCase
{
    public function testSelectResultTypeGeneratesScalarMapping(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-scalar.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $statement = $mapping->mapper->getStatement('countUsers');
        $this->assertNotNull($statement);
        $this->assertSame('int', $statement->select?->resultType);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        $count = $mapper->publicMethod('countUsers');
        self::assertStringContainsString('reset($row)', $count);
        self::assertStringContainsString('return (int)($value);', $count);

        $ids = $mapper->publicMethod('listUserIds');
        self::assertStringContainsString('foreach ($data as $row)', $ids);
        self::assertStringContainsString('reset($row)', $ids);
        self::assertStringContainsString('$items[] = (int)($value);', $ids);
    }

    public function testSelectResultTypeArrayReturnsRawRows(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-raw.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $statement = $mapping->mapper->getStatement('listUsers');
        $this->assertNotNull($statement);
        $this->assertSame('array', $statement->select?->resultType);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $mapperPath = 'Archetype/Codegen/User/ExampleUser/ExampleUserMapper.php';

        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);
        self::assertStringContainsString('return $this->dataAccess->listUsers();', $mapper->publicMethod('listUsers'));
    }

    public function testSelectResultTypeMismatchFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/select/select-resulttype-mismatch.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectResultTypeWithResultMapFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/select/select-resulttype-with-resultmap.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectResultTypeInvalidFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/select/select-resulttype-invalid.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectResultTypeArrayWithScalarReturnFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/select/select-resulttype-array-invalid-return.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }
}
