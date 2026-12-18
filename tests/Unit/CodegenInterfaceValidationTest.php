<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Ir\ParamIr;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenInterfaceValidationTest extends TestCase
{
    public function testXmlInterfaceWinsUnlessOverrideWasRequested(): void
    {
        $parser = new MapperXmlParser();
        $xml = '<mapper namespace="Test\Demo" interface="Test\Unit\XmlMethods"><select id="all" resultType="array">SELECT 1</select></mapper>';
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $default = $parser->parseString($xml, ExplicitMethods::class);
            $override = $parser->parseString($xml, ExplicitMethods::class, interfaceOverride: true);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString('using XML value', $warnings[0]);
        self::assertSame(XmlMethods::class, $default->getInterface());
        self::assertSame(ExplicitMethods::class, $override->getInterface());
    }

    public function testInheritedMethodRetainsDeclaringScopeForDefaultConstants(): void
    {
        $method = new \ReflectionMethod(SignatureProxy::class, 'entry');
        [$signature, $arguments] = (new GeneratorContext())->renderReflectionParameters($method);
        self::assertSame('$start, $end, $max, $mode', $arguments);
        self::assertSame(
            'int $start = \Test\Unit\SignatureBase::START, int $end = \Test\Unit\SignatureCollection::END, '
            . 'int $max = \PHP_INT_MAX, \Test\Unit\SignatureMode $mode = \Test\Unit\SignatureMode::Read',
            $signature,
        );
    }

    public function testDeclarationAndForwardingUseDifferentReferenceAndVariadicSyntax(): void
    {
        $method = new \ReflectionMethod(SignatureCollection::class, 'forward');
        self::assertSame(
            ['int &$count, string ...$names', '$count, ...$names'],
            (new GeneratorContext())->renderReflectionParameters($method),
        );
    }

    public function testSameMethodNameKeepsEachInterfaceAndSqlOnlyArgumentsIndependent(): void
    {
        $context = new GeneratorContext();
        $parser = new MapperXmlParser();
        $xml = '<mapper namespace="Test\Demo"><select id="all" resultType="array">SELECT #{key}</select></mapper>';
        $first = $parser->parseString($xml, NumericKeys::class);
        $second = $parser->parseString($xml, TextKeys::class);
        $plain = $parser->parseString($xml);
        $statement = $plain->getStatement('all');

        self::assertSame(['int $key', '$key'], $context->renderStatementParameters($first, $first->getStatement('all')));
        self::assertSame(['mixed $key', '$key'], $context->renderStatementParameters($plain, $statement));
        self::assertSame(['string $key', '$key'], $context->renderStatementParameters($second, $second->getStatement('all')));
        self::assertSame(['int $key', '$key'], $context->renderStatementParameters($first, $first->getStatement('all')));
        $statement->addParam(new ParamIr('limit', 2));
        self::assertSame(['mixed $key, mixed $limit', '$key, $limit'], $context->renderStatementParameters($plain, $statement));
    }

    public static function unsupportedDefaults(): iterable
    {
        yield 'constructor' => ['options', 'SignatureCollection::options($options)'];
        yield 'nested constructor' => ['definitions', 'SignatureCollection::definitions($items)'];
        yield 'private class constant' => ['privateValue', 'SignatureCollection::HIDDEN'];
    }

    /** @dataProvider unsupportedDefaults */
    public function testUnsupportedDefaultFailsBeforeInvalidPhpIsWritten(string $name, string $reason): void
    {
        $method = new \ReflectionMethod(SignatureCollection::class, $name);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($reason);
        (new GeneratorContext())->renderReflectionParameters($method);
    }

    public function testInvalidInterfaceAttributeFailsFast(): void
    {
        $parser = new MapperXmlParser();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Iface" interface="Bad/Interface">
</mapper>
XML;

        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage('Invalid interface');

        $parser->parseString($xml);
    }
}

interface XmlMethods
{
    public function all(): array;
}

interface ExplicitMethods extends XmlMethods {}

interface NumericKeys
{
    public function all(int $key): array;
}

interface TextKeys
{
    public function all(string $key): array;
}

enum SignatureMode
{
    case Read;
}

class SignatureBase
{
    protected const int START = 1;
}

class SignatureCollection extends SignatureBase
{
    public const int END = 10;
    private const int HIDDEN = 0;

    public function forward(int &$count, string ...$names): void {}

    public function entry(
        int $start = parent::START,
        int $end = self::END,
        int $max = PHP_INT_MAX,
        SignatureMode $mode = SignatureMode::Read,
    ): void {}

    public function options(\stdClass $options = new \stdClass()): void {}
    public function definitions(array $items = [['entry' => new \stdClass()]]): void {}
    public function privateValue(int $initial = self::HIDDEN): void {}
}

final class SignatureProxy extends SignatureCollection {}
