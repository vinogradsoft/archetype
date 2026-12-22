<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

final class CodegenSelectKeyTest extends TestCase
{
    /** @dataProvider keyAttributes */
    public function testSelectKeyRejectsAnotherKeySourceOnTheInsert(string $attribute): void
    {
        $xml = '<mapper namespace="Demo"><insert id="put" ' . $attribute . '="id">'
            . 'INSERT INTO items (n) VALUES (1)<selectKey>SELECT 1</selectKey></insert></mapper>';
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('selectKey attributes on <insert> are not allowed');
        (new MappingCompiler())->validateXml($xml);
    }

    public static function keyAttributes(): array
    {
        return [['returning'], ['keyFromParam'], ['keyProperty']];
    }

    /** @dataProvider invalidKeyQueries */
    public function testSelectKeyEnforcesItsOwnSqlAndAttributeRules(string $options, string $key, string $message): void
    {
        $xml = '<mapper namespace="Demo"><insert id="put" ' . $options . '>'
            . 'INSERT INTO items (n) VALUES (1)' . $key . '</insert></mapper>';
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        (new MappingCompiler())->validateXml($xml);
    }

    public static function invalidKeyQueries(): iterable
    {
        yield 'unknown attribute' => [
            '', '<selectKey custom="value">SELECT 1</selectKey>', "Unsupported attribute 'custom' in <selectKey>",
        ];
        yield 'dynamic query' => [
            '', '<selectKey>SELECT <if test="id != null">1</if></selectKey>', 'Nested tag is not allowed inside <selectKey>',
        ];
        foreach (['', 'textSubstitution="none"'] as $mode) {
            yield [$mode, '<selectKey>SELECT ${id}</selectKey>', 'Text substitution ${...} is not allowed'];
        }
    }

    public function testSelectKeyDistinguishesTextSubstitutionFromBinding(): void
    {
        foreach (['identifier' => ['${id}', '${id}'], 'none' => ['#{id}', ':id']] as $mode => [$input, $expected]) {
            $xml = '<mapper namespace="Demo"><insert id="put" textSubstitution="' . $mode . '">'
                . 'INSERT INTO items (n) VALUES (1)<selectKey>SELECT ' . $input . '</selectKey></insert></mapper>';
            $mapper = (new MappingCompiler())->validateXml($xml);
            self::assertSame('SELECT ' . $expected, $mapper->getStatement('put')?->insert?->selectKey?->sql);
        }
    }

    public function testSelectKeyIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-selectkey.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);

        $selectKey = $statement->insert?->selectKey;
        $this->assertNotNull($selectKey);
        $this->assertSame('SELECT LAST_INSERT_ID()', $selectKey->sql);
        $this->assertSame('AFTER', $selectKey->order);
        $this->assertSame('int', $selectKey->resultType);
    }

    public function testSelectKeyBeforeIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-before.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyResultTypeMismatchIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-mismatch.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyResolvesObjectParam(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-keyproperty.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->insert?->selectKey;
        $this->assertNotNull($selectKey);

        $this->assertSame('user', $selectKey->keyParam);
        $this->assertSame('id', $selectKey->keyProperty);
    }

    public function testSelectKeyKeyPropertyWithExplicitParam(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-keyproperty-param.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->insert?->selectKey;
        $this->assertNotNull($selectKey);

        $this->assertSame('user', $selectKey->keyParam);
        $this->assertSame('id', $selectKey->keyProperty);
    }

    public function testSelectKeyKeyPropertyIsAmbiguous(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyproperty-ambiguous.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyUnknownParamIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyproperty-unknown.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyObjectParamInPlaceholdersIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyproperty-object-placeholder.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyPropertyNonObjectParamIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyproperty-nonobject.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyFromParamIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyfromparam.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->insert?->selectKey;
        $this->assertNotNull($selectKey);

        $this->assertSame('uuid', $selectKey->keyProperty);
        $this->assertSame('uuid', $selectKey->keyFromParam);
        $this->assertSame('string', $selectKey->resultType);
    }

    public function testSelectKeyKeyFromParamWithSqlIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyfromparam-nonempty.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testSelectKeyKeyFromParamObjectIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/selectkey/selectkey-keyfromparam-object.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertKeyFromParamAttributeIsParsed(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-keyfromparam-attr.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->insert?->selectKey;
        $this->assertNotNull($selectKey);

        $this->assertSame('uuid', $selectKey->keyProperty);
        $this->assertSame('uuid', $selectKey->keyFromParam);
        $this->assertSame('', $selectKey->sql);
    }

    public function testInsertKeyFromParamWithSelectKeyIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-keyfromparam-conflict.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testInsertKeyPropertyWithoutSelectKeyUsesLastInsertId(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-keyproperty-lastinsert.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $statement = $mapper->getStatement('insertUser');
        $this->assertNotNull($statement);
        $selectKey = $statement->insert?->selectKey;
        $this->assertNotNull($selectKey);

        $this->assertSame('', $selectKey->sql);
        $this->assertSame('user', $selectKey->keyParam);
        $this->assertSame('id', $selectKey->keyProperty);
    }

    public function testInsertKeyPropertyWithoutObjectParamIsRejected(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/insert/insert-keyproperty-only.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }
}
