<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;

interface ReportValue
{
    #[Select('SELECT 1')]
    public function value(): int;
}

#[Mapper('App\Reports')]
interface ReportQueries extends ReportValue {}

#[Mapper('App_2\Daily3')]
interface DailyQueries extends ReportValue {}

#[Mapper('  \App\Reports\\  ')]
interface PaddedQueries extends ReportValue {}

#[Mapper('App\Bad-Name')]
interface InvalidReportQueries extends ReportValue {}

#[Mapper('App\2Daily')]
interface NumericSegmentQueries extends ReportValue {}

#[Mapper('App\\\\Daily')]
interface EmptySegmentQueries extends ReportValue {}

#[Mapper('')]
interface EmptyNamespaceQueries extends ReportValue {}

#[Mapper('\\')]
interface SeparatorOnlyQueries extends ReportValue {}

final class MapperNamespaceTest extends TestCase
{
    public static function validNames(): iterable
    {
        yield [ReportQueries::class, 'App\Reports'];
        yield [DailyQueries::class, 'App_2\Daily3'];
        yield [PaddedQueries::class, 'App\Reports'];
    }

    /** @dataProvider validNames */
    public function testBothInputsGenerateTheSameClasses(string $interface, string $expected): void
    {
        $compiler = new MappingCompiler();
        $xml = $compiler->compileXml(self::xml(self::name($interface)), $interface);
        $attributes = $compiler->compileAttributes($interface);
        self::assertSame($expected, $xml->mapper->getNamespace());
        self::assertSame($expected, $attributes->mapper->getNamespace());
        self::assertEquals($xml->symbols, $attributes->symbols);
        $generator = new StubGenerator();
        self::assertSame($generator->generate($xml)->all(), $generator->generate($attributes)->all());
    }

    public static function invalidNames(): iterable
    {
        foreach ([
            InvalidReportQueries::class, NumericSegmentQueries::class, EmptySegmentQueries::class,
            EmptyNamespaceQueries::class, SeparatorOnlyQueries::class,
        ] as $interface) {
            foreach (['parse', 'validate', 'compile'] as $phase) {
                yield "{$interface} {$phase}" => [$interface, $phase];
            }
        }
    }

    /** @dataProvider invalidNames */
    public function testAttributeRejectsTheNameAtTheInputBoundary(string $interface, string $phase): void
    {
        $compiler = new MappingCompiler();
        try {
            match ($phase) {
                'parse' => (new AttributeParser())->parseDraft($interface),
                'validate' => $compiler->validateAttributes($interface),
                'compile' => $compiler->compileAttributes($interface),
            };
            self::fail("Accepted invalid #[Mapper] on {$interface}");
        } catch (MappingException $error) {
            self::assertStringContainsString("Invalid namespace '" . self::name($interface) . "'", $error->description);
            self::assertStringContainsString('#[Mapper]', $error->description);
            self::assertStringContainsString($interface, $error->description);
            self::assertNull($error->xmlLine);
        }
    }

    /** @dataProvider invalidNames */
    public function testXmlRejectsTheNameAtTheMapperElement(string $interface, string $phase): void
    {
        $compiler = new MappingCompiler();
        $raw = self::name($interface);
        $xml = self::xml($raw);
        try {
            match ($phase) {
                'parse' => (new MapperXmlParser())->parseDraft($xml, $interface),
                'validate' => $compiler->validateXml($xml, $interface),
                'compile' => $compiler->compileXml($xml, $interface),
            };
            self::fail("Accepted invalid XML namespace '{$raw}'");
        } catch (MappingException $error) {
            self::assertStringContainsString("Invalid namespace '{$raw}'", $error->description);
            self::assertSame(2, $error->xmlLine);
        }
    }

    private static function name(string $interface): string
    {
        return (new \ReflectionClass($interface))->getAttributes(Mapper::class)[0]->newInstance()->namespace;
    }

    private static function xml(string $name): string
    {
        return <<<XML
<?xml version="1.0"?>
<mapper namespace="{$name}"><select id="value" resultType="int">SELECT 1</select></mapper>
XML;
    }
}
