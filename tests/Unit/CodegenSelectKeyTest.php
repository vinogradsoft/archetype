<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenSelectKeyTest extends TestCase
{
    public function testSelectKeyIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-selectkey.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);

        $selectKey = $statement->getSelectKey();
        $this->assertNotNull($selectKey);
        $this->assertSame('SELECT LAST_INSERT_ID()', $selectKey->getSql());
        $this->assertSame('AFTER', $selectKey->getOrder());
        $this->assertSame('int', $selectKey->getResultType());
    }

    public function testSelectKeyBeforeIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-before.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyResultTypeMismatchIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-mismatch.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyResolvesObjectParam(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-keyproperty.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->getSelectKey();
        $this->assertNotNull($selectKey);

        $this->assertSame('user', $selectKey->getKeyParam());
        $this->assertSame('id', $selectKey->getKeyProperty());
    }

    public function testSelectKeyKeyPropertyWithExplicitParam(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-keyproperty-param.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->getSelectKey();
        $this->assertNotNull($selectKey);

        $this->assertSame('user', $selectKey->getKeyParam());
        $this->assertSame('id', $selectKey->getKeyProperty());
    }

    public function testSelectKeyKeyPropertyIsAmbiguous(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyproperty-ambiguous.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyUnknownParamIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyproperty-unknown.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyObjectParamInPlaceholdersIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyproperty-object-placeholder.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyNonObjectParamIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyproperty-nonobject.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyFromParamIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyfromparam.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->getSelectKey();
        $this->assertNotNull($selectKey);

        $this->assertSame('uuid', $selectKey->getKeyProperty());
        $this->assertSame('uuid', $selectKey->getKeyFromParam());
        $this->assertSame('string', $selectKey->getResultType());
    }

    public function testSelectKeyKeyFromParamWithSqlIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyfromparam-nonempty.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyFromParamObjectIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/selectkey/selectkey-keyfromparam-object.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertKeyFromParamAttributeIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-keyfromparam-attr.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->getSelectKey();
        $this->assertNotNull($selectKey);

        $this->assertSame('uuid', $selectKey->getKeyProperty());
        $this->assertSame('uuid', $selectKey->getKeyFromParam());
        $this->assertSame('', $selectKey->getSql());
    }

    public function testInsertKeyFromParamWithSelectKeyIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-keyfromparam-conflict.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertKeyPropertyWithoutSelectKeyUsesLastInsertId(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-keyproperty-lastinsert.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->getSelectKey();
        $this->assertNotNull($selectKey);

        $this->assertSame('', $selectKey->getSql());
        $this->assertSame('user', $selectKey->getKeyParam());
        $this->assertSame('id', $selectKey->getKeyProperty());
    }

    public function testInsertKeyPropertyWithoutObjectParamIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/insert/insert-keyproperty-only.xml');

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
