<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;

final class CodegenBindTest extends TestCase
{
    /** @dataProvider invalidScopes */
    public function testLocalNamesAreCheckedWithoutAnInterface(string $sql, string $expected): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($expected);
        (new MappingCompiler())->validateXml(
            '<mapper namespace="Test\Scopes" tenantParam="tenantId" tenantColumn="tenant_id">'
            . '<select id="find" resultType="array">SELECT id FROM posts ' . $sql . '</select></mapper>'
        );
    }

    public static function invalidScopes(): iterable
    {
        yield 'forward' => ['WHERE id = #{x} <bind name="x" value="id"/>', "Bind 'x'"];
        yield 'test' => ['<if test="x != null">WHERE enabled</if><bind name="x" value="id"/>', "Bind 'x'"];
        yield 'after branch' => ['<if test="ok"><bind name="x" value="id"/></if> WHERE id = #{x}', "Bind 'x'"];
        yield 'after loop' => ['<foreach collection="ids" item="id"><bind name="x" value="id"/></foreach> WHERE id = #{x}', "Bind 'x'"];
        yield 'duplicate' => ['<bind name="x" value="id"/><bind name="x" value="id"/>', 'Duplicate <bind>'];
        yield 'policy' => ['<bind name="tenantId" value="id"/>', 'tenantId'];
        yield 'implicit text' => ['<bind name="x" value="id"/> ORDER BY ${x}', 'textSubstitution'];
        yield 'loop text' => ['ORDER BY <foreach collection="fields" item="field">${field}</foreach>', 'textSubstitution'];
    }

    public function testBindIsParsedAndMakesDynamic(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-bind.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $statement = $mapping->mapper->getStatement('findUsers');

        $this->assertNotNull($statement);
        $this->assertTrue($statement->isDynamic());
        $this->assertSame(['pattern'], $statement->inputs->bindNames);
        $this->assertSame(['username'], $statement->inputs->bindParams);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($path, $files);
        $this->assertStringContainsString("\$pattern = '%' . \$username . '%';", $files[$path]);
    }

    public function testBindFunctionsAndReferenceGenerateCode(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-bind-functions.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($path, $files);
        $code = $files[$path];
        $posBase = strpos($code, "\$base = trim(\$username);");
        $posPattern = strpos($code, "\$pattern = '%' . strtoupper(\$base) . '%';");

        $this->assertNotFalse($posBase);
        $this->assertNotFalse($posPattern);
        $this->assertTrue($posBase < $posPattern);
    }

    public function testForeachEmitsTheSameLocalKeyForTheMarkerAndBinding(): void
    {
        $compiler = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-foreach.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);

        $generator = new StubGenerator();
        $files = $generator->generate($mapping)->all();
        $path = 'Archetype/Codegen/User/ExampleUser/ExampleUserDataAccess.php';

        $this->assertArrayHasKey($path, $files);
        $code = (new GeneratedClassSource($files[$path], $mapping->symbols->dataAccess))->publicMethod('findByIds');
        self::assertStringContainsString('applyTrim', $code);
        self::assertSame(1, preg_match('/\\[(\\$key\\d+)\\] = \\$__item\\d+;/', $code, $match));
        self::assertStringContainsString(":' . " . $match[1], $code);
        $this->assertMatchesRegularExpression("/'__foreach_local_[0-9]+_' \\. \\\$__i[0-9]+;/", $code);
        self::assertStringContainsString('array_key_exists(' . $match[1] . ', ', $code);
        $this->assertStringContainsString("Dynamic foreach bind key collision", $code);
        $this->assertStringNotContainsString("preg_replace('/:id", $code);
    }

    public function testBindInvalidNameFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/bind/bind-invalid-name.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testBindUnknownParamFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/bind/bind-unknown-param.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testBindNameCollisionFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/bind/bind-name-collision.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testBindForwardReferenceFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/bind/bind-forward-reference.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testBindDuplicateFails(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/bind/bind-duplicate.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }
}
