<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use PHPUnit\Framework\TestCase;

final class CodegenParamTypeValidationTest extends TestCase
{
    public function testInterfaceOrderAndParameterKindsSurviveValidation(): void
    {
        $mapper = (new MappingCompiler())->validateXml(<<<'XML'
            <mapper namespace="Test\Validation">
              <select id="compare" resultType="array">
                SELECT #{right.id}, #{value}, #{options.id}, #{left.id}, #{count}
              </select>
            </mapper>
            XML, ParameterValidationMethods::class);

        $statement = $mapper->getStatement('compare');
        $signature = $statement->getMethodSignature();
        self::assertSame(['value', 'left', 'right', 'count', 'options'], $statement->getParamOrder());
        self::assertTrue($signature->parameters['left']->allowsNull);
        self::assertFalse($signature->parameters['right']->allowsNull);
        self::assertSame('left', $signature->firstParameterOfClass('\stdClass'));
        self::assertSame(\stdClass::class, $signature->parameterClass('right'));
        self::assertSame(['left' => 'stdClass', 'right' => 'stdClass', 'options' => 'object'], $signature->objectParameters());
        self::assertNull($signature->parameterClass('options'));
        self::assertNull($signature->parameters['value']->name);
        self::assertSame('int', $signature->parameters['count']->name);
    }

    public function testOnlyStatementsWithoutAnInterfaceInferArgumentOrderAndReturnTypeFromXml(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Validation">
              <select id="raw" resultType="array">SELECT #{second}, #{first}, #{second}</select>
            </mapper>
            XML;
        $parser = new MappingCompiler();
        $inferred = $parser->validateXml($xml)->getStatement('raw');
        self::assertNull($inferred->getMethodSignature());
        self::assertSame(['second', 'first'], $inferred->getParamOrder());
        self::assertSame('array', $inferred->getReturnType());

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $declared = $parser->validateXml($xml, ParameterValidationMethods::class)->getStatement('raw');
        } finally {
            restore_error_handler();
        }
        self::assertSame(['first', 'second'], $declared->getParamOrder());
        self::assertNull($declared->getReturnType());
        self::assertSame('array', $declared->getSelectResultType());
        self::assertSame(["Return type 'mixed' for select is allowed but not recommended: raw"], $warnings);
    }

    /** @dataProvider conflictingErrors */
    public function testFirstErrorFollowsStatementValidationOrder(string $body, string $message): void
    {
        $xml = '<mapper namespace="Test\Validation">'
            . '<select id="find" resultType="array">SELECT 1 ' . $body . '</select>'
            . '<select id="missing" resultType="array">SELECT 2</select>'
            . '</mapper>';

        try {
            (new MappingCompiler())->validateXml($xml, ParameterValidationMethods::class);
            self::fail('A malformed method contract passed validation.');
        } catch (MappingException $error) {
            self::assertSame($message, $error->description);
            self::assertSame('find', $error->statementId);
            self::assertSame(1, $error->xmlLine);
        }
    }

    public static function conflictingErrors(): iterable
    {
        $interface = ParameterValidationMethods::class;
        $bind = '<bind name="val" value="badBind"/>';
        $test = '<if test="badTest"> AND enabled = 1</if>';
        $loop = '<foreach collection="id" item="entry">#{entry}</foreach>';

        yield 'placeholder before bind' => [
            $bind . ' WHERE id = #{badSql}' . $test,
            "Unknown parameter 'badSql' for method find in {$interface}",
        ];
        yield 'bind before condition' => [
            $bind . $test . $loop,
            "Unknown parameter 'badBind' for bind in {$interface}",
        ];
        yield 'condition before collection' => [
            $test . $loop,
            "Unknown parameter 'badTest' for test expression in {$interface}",
        ];
        yield 'collection before unused arguments' => [
            $loop,
            "Unsupported parameter type for foreach collection 'id' in {$interface}",
        ];
        yield 'unused arguments keep declaration order' => [
            ' WHERE id = #{id}',
            'Interface parameters not used in SQL for find: value, active',
        ];
    }

    public function testRejectsUnionParamType(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/params/invalid-union.xml');

        $this->assertFileExists($path);
        $this->expectException(MappingException::class);
        $parser->validateFile($path);
    }

    public function testAllowsNullableParamType(): void
    {
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/params/nullable-param.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

        $this->assertSame(
            'Archetype\\Codegen\\User\\ExampleUser\\Nullable\\NullableRepository',
            $mapper->getInterface()->name
        );

        $statement = $mapper->getStatement('getUser');
        $this->assertNotNull($statement);
        $this->assertSame('Archetype\\Codegen\\User\\ExampleUser\\User', $statement->getReturnType());
        $this->assertTrue($statement->returnAllowsNull());
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

interface ParameterValidationMethods
{
    public function find(string $value, int $id, bool $active): array;

    public function compare($value, ?\stdClass $left, \stdClass $right, int $count, object $options): array;

    public function raw(int $first, int $second);
}
