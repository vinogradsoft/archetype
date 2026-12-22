<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StatementParameters;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Php\PhpMethodSignature;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;

final class CodegenInterfaceValidationTest extends TestCase
{
    /** @dataProvider unsupportedSignatures */
    public function testRejectsTheEntireSignatureBeforeInferringSqlTypes(
        string $mode,
        string $interface,
        string $reason,
        string $parameter,
    ): void {
        $xml = new MappingCompiler();
        $attributes = new AttributeParser();
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($reason . ' in ' . $interface . '::read(' . $parameter . ')');
        if ($mode === 'xml') {
            $xml->validateXml(
                '<mapper namespace="Test\Queries"><select id="read" resultType="int">SELECT #{id}</select></mapper>',
                $interface,
            );
        } elseif ($mode === 'attributes') {
            $xml->validateAttributes($interface);
        } else {
            $draft = (new MapperXmlParser())->parseDraft('<mapper namespace="Test\Queries"/>');
            $attributes->collectInto($draft, $interface);
            $xml->validateDraft($draft);
        }
    }

    public static function unsupportedSignatures(): iterable
    {
        foreach (['xml', 'attributes', 'hybrid'] as $mode) {
            foreach ([
                StaticRead::class => ['Static mapper method', ''],
                InheritedReferenceRead::class => ['Return by reference', ''],
                UnionRead::class => ["Unsupported parameter type 'string|int'", '$id'],
                IntersectionRead::class => ["Unsupported return type 'Countable&Iterator'", ''],
                CompoundInput::class => ["Unsupported parameter type '(Countable&Iterator)|int'", '$id'],
                CompoundResult::class => ["Unsupported return type '(Countable&Iterator)|int'", ''],
                CompoundVariadic::class => ["Unsupported parameter type '(Countable&Iterator)|int'", '$id'],
                RelativeResult::class => ["Cannot return the declaring interface '" . RelativeResult::class . "'", ''],
                InheritedRelativeResult::class => ["Cannot return the declaring interface '" . RelativeResult::class . "'", ''],
                NamedRelativeResult::class => ["Cannot return the declaring interface '" . NamedRelativeResult::class . "'", ''],
                NeverResult::class => ["Unsupported return type 'never'", ''],
            ] as $interface => [$reason, $parameter]) {
                yield "{$mode} {$interface}" => [$mode, $interface, $reason, $parameter];
            }
        }
    }

    public function testClassNameInPlaceOfInterfaceIsReportedAsSuch(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Not an interface: ' . \stdClass::class);
        (new MappingCompiler())->validateXml('<mapper namespace="Test\Queries" interface="stdClass"/>');
    }

    public function testInheritedSelfParameterUsesItsDeclaringInterface(): void
    {
        $mapper = (new MappingCompiler())->validateXml(
            '<mapper namespace="Test\Queries"><select id="read" resultType="int">SELECT #{other.id}</select></mapper>',
            InheritedRelativeInput::class,
        );
        $signature = $mapper->getStatement('read')->signature;
        self::assertSame(RelativeInput::class, $signature->parameterClass('other'));
    }

    public function testVariadicArgumentsCannotBeBoundAsOneScalar(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unsupported parameter type for SQL placeholder 'ids' in " . VariadicRead::class . '::read()');
        (new MappingCompiler())->validateXml(
            '<mapper namespace="Test\Queries"><select id="read" resultType="int">SELECT #{ids}</select></mapper>',
            VariadicRead::class,
        );
    }

    public function testXmlInterfaceWinsUnlessOverrideWasRequested(): void
    {
        $parser = new MappingCompiler();
        $xml = '<mapper namespace="Test\Demo" interface="Test\Unit\XmlMethods"><select id="all" resultType="array">SELECT 1</select></mapper>';
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_USER_WARNING);
        try {
            $default = $parser->validateXml($xml, ExplicitMethods::class);
            $override = $parser->validateXml($xml, ExplicitMethods::class, interfaceOverride: true);
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $warnings);
        self::assertStringContainsString('using XML value', $warnings[0]);
        self::assertSame(XmlMethods::class, $default->getInterface()->name);
        self::assertSame(ExplicitMethods::class, $override->getInterface()->name);
    }

    public function testInheritedMethodRetainsDeclaringScopeForDefaultConstants(): void
    {
        $method = new \ReflectionMethod(SignatureProxy::class, 'entry');
        [$signature, $arguments] = PhpMethodSignature::parameters($method);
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
            PhpMethodSignature::parameters($method),
        );
    }

    public function testSameMethodNameKeepsEachInterfaceAndSqlOnlyArgumentsIndependent(): void
    {
        $parser = new MappingCompiler();
        $xml = '<mapper namespace="Test\Demo"><select id="all" resultType="array">SELECT #{key}</select></mapper>';
        $first = $parser->compileXml($xml, NumericKeys::class);
        $second = $parser->compileXml($xml, TextKeys::class);
        $plain = $parser->validateXml($xml);
        $statement = $plain->getStatement('all');

        $numeric = (new GeneratorContext($first))->parameters($first->select('all'));
        $implicit = new StatementParameters($statement->getParamOrder(), $statement->signature);
        $text = (new GeneratorContext($second))->parameters($second->select('all'));
        self::assertSame('int $key', $numeric->declaration);
        self::assertSame('mixed $key', $implicit->declaration);
        self::assertSame('string $key', $text->declaration);
        self::assertSame('$key', $numeric->arguments);
        $statement = $parser->validateXml(str_replace('#{key}', '#{key}, #{limit}', $xml))->getStatement('all');
        $updated = new StatementParameters($statement->getParamOrder(), $statement->signature);
        self::assertSame('mixed $key, mixed $limit', $updated->declaration);
        self::assertSame('$key, $limit', $updated->arguments);
        self::assertSame('$key', $implicit->arguments);
        self::assertSame('$key', $text->arguments);
    }

    public static function unsupportedDefaults(): iterable
    {
        yield 'constructor' => ['options', 'SignatureCollection::options($options)'];
        yield 'nested constructor' => ['definitions', 'SignatureCollection::definitions($items)'];
        yield 'private class constant' => ['privateValue', 'SignatureCollection::HIDDEN'];
        yield 'unavailable declaring class' => ['unknownValue', 'Unknown class or interface for default constant Test\Unit\MissingDefaults::START'];
    }

    /** @dataProvider unsupportedDefaults */
    public function testUnsupportedDefaultFailsBeforeInvalidPhpIsWritten(string $name, string $reason): void
    {
        $method = new \ReflectionMethod(SignatureCollection::class, $name);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($reason);
        PhpMethodSignature::parameters($method);
    }

    public function testInvalidInterfaceAttributeFailsFast(): void
    {
        $parser = new MappingCompiler();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<mapper namespace="App\Audit\Iface" interface="Bad/Interface">
</mapper>
XML;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid interface');

        $parser->validateXml($xml);
    }
}

#[Mapper('Test\Queries')]
interface StaticRead
{
    #[Select('SELECT #{id}')]
    public static function read(int $id): int;
}

interface ReferenceRead
{
    #[Select('SELECT #{id}')]
    public function &read(int $id): int;
}

#[Mapper('Test\Queries')]
interface InheritedReferenceRead extends ReferenceRead {}

#[Mapper('Test\Queries')]
interface UnionRead
{
    #[Select('SELECT #{id}')]
    public function read(int|string $id): int;
}

#[Mapper('Test\Queries')]
interface IntersectionRead
{
    #[Select('SELECT #{id}')]
    public function read(int $id): \Countable&\Iterator;
}

#[Mapper('Test\Queries')]
interface CompoundInput
{
    #[Select('SELECT #{id}')]
    public function read((\Countable&\Iterator)|int $id): int;
}

#[Mapper('Test\Queries')]
interface CompoundResult
{
    #[Select('SELECT #{id}')]
    public function read(int $id): (\Countable&\Iterator)|int;
}

#[Mapper('Test\Queries')]
interface CompoundVariadic
{
    #[Select('SELECT #{id}')]
    public function read((\Countable&\Iterator)|int ...$id): int;
}

interface VariadicRead
{
    public function read(int ...$ids): int;
}

#[Mapper('Test\Queries')]
interface RelativeResult
{
    #[Select('SELECT #{id}')]
    public function read(int $id): ?self;
}

#[Mapper('Test\Queries')]
interface InheritedRelativeResult extends RelativeResult {}

#[Mapper('Test\Queries')]
interface NamedRelativeResult
{
    #[Select('SELECT #{id}')]
    public function read(int $id): ?NamedRelativeResult;
}

interface RelativeInput
{
    public function read(self $other): int;
}

interface InheritedRelativeInput extends RelativeInput {}

#[Mapper('Test\Queries')]
interface NeverResult
{
    #[Select('SELECT #{id}')]
    public function read(int $id): never;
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
    public function unknownValue(int $initial = MissingDefaults::START): void {}
}

final class SignatureProxy extends SignatureCollection {}
