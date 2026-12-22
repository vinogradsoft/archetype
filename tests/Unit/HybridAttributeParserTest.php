<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlDocument;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;
use PHPUnit\Framework\TestCase;
use Test\Support\Interfaces\HybridDuplicateRepository;
use Test\Support\Interfaces\HybridOrderRepository;
use Test\Support\Interfaces\ResultMapWithoutSelectRepository;

#[Mapper('App\Bad-Name', xml: 'report.xml')]
interface InvalidHybridName
{
    #[Select('SELECT 1')]
    public function value(): int;
}

#[Mapper('App\Report')]
interface RepeatedSelect
{
    #[Select('SELECT 1')]
    #[Select('SELECT 2')]
    public function read(): int;
}

#[Mapper('App\Report')]
interface AmbiguousOperation
{
    #[Select('SELECT 1')]
    #[Update('UPDATE items SET active = 1')]
    public function change(): int;
}

#[Mapper('App\Report')]
interface RepeatedMap
{
    #[Select('SELECT 1')]
    #[ResultMap('First')]
    #[ResultMap('Second')]
    public function read(): array;
}

#[Mapper('App\Report')]
interface MissingSqlArgument
{
    #[Select]
    public function read(): int;
}

#[Mapper('App\HybridChecks')]
interface HybridChecks
{
    #[Select('SELECT COUNT(*) FROM words WHERE code<trim (label)')]
    public function countWords(): int;

    #[Select('SELECT 20')]
    public function existing(): int;
}

final class HybridAttributeParserTest extends TestCase
{
    private const string XML_PATH = __DIR__ . '/../fixtures/xml/hybrid/hybrid-order-mapper.xml';

    private function hybrid(string $interface): MapperIr
    {
        $draft = (new MapperXmlParser())->parseDraft(MapperXmlDocument::readFile(self::XML_PATH), $interface, true);
        (new AttributeParser())->collectInto($draft, $interface);
        return (new MappingCompiler())->validateDraft($draft);
    }

    public function testHybridMergesXmlAndAttributeStatements(): void
    {
        $mapper = $this->hybrid(HybridOrderRepository::class);

        // XML-defined statement
        $this->assertNotNull($mapper->getStatement('search'));
        // Attribute-defined statements
        $this->assertNotNull($mapper->getStatement('countAll'));
        $this->assertNotNull($mapper->getStatement('create'));
    }

    public function testHybridXmlStatementPreservesResultMap(): void
    {
        $mapper = $this->hybrid(HybridOrderRepository::class);

        $search = $mapper->getStatement('search');
        $this->assertNotNull($search);
        $this->assertSame('OrderMap', $search->resultMapId);

        // ResultMap itself should be present
        $this->assertNotNull($mapper->getResultMap('OrderMap'));
    }

    public function testHybridAttributeStatementHasCorrectKind(): void
    {
        $mapper = $this->hybrid(HybridOrderRepository::class);

        $countAll = $mapper->getStatement('countAll');
        $this->assertNotNull($countAll);
        $this->assertSame(StatementIr::KIND_SELECT, $countAll->kind);

        $create = $mapper->getStatement('create');
        $this->assertNotNull($create);
        $this->assertSame(StatementIr::KIND_INSERT, $create->kind);
    }

    public static function hybridCompilation(): iterable
    {
        yield 'direct' => [false];
        yield 'after partial validation' => [true];
    }

    /** @dataProvider hybridCompilation */
    public function testXmlCannotHideAnInvalidAttributeNamespace(bool $partial): void
    {
        $compiler = new MappingCompiler();
        $xml = '<mapper namespace="App\XmlReport"/>';
        $interface = InvalidHybridName::class;
        try {
            if ($partial) {
                $draft = (new MapperXmlParser())->parseDraft($xml, $interface);
                $compiler->validateDraft($draft);
                (new AttributeParser())->collectInto($draft, $interface);
            } else {
                $compiler->compileXml($xml, $interface, hybrid: new Mapper('App\Bad-Name'));
            }
            self::fail('The discarded attribute namespace still needs to be valid.');
        } catch (MappingException $error) {
            self::assertStringContainsString($interface . ' #[Mapper]', $error->description);
            self::assertStringContainsString("Invalid namespace 'App\\Bad-Name'", $error->description);
            self::assertNull($error->xmlLine);
            if ($partial) {
                self::assertSame('App\XmlReport', $draft->mapper->getNamespace());
                self::assertSame([], $draft->mapper->getStatements());
            }
        }
    }

    public static function invalidAttributes(): iterable
    {
        yield 'missing select' => [ResultMapWithoutSelectRepository::class, 'badMethod', '#[ResultMap]'];
        yield 'different operations' => [AmbiguousOperation::class, 'change', 'multiple statement attributes'];
        yield 'same operation twice' => [RepeatedSelect::class, 'read', 'multiple statement attributes'];
        yield 'two maps' => [RepeatedMap::class, 'read', 'multiple #[ResultMap] attributes'];
        yield 'missing SQL argument' => [MissingSqlArgument::class, 'read', 'Select'];
    }

    /** @dataProvider invalidAttributes */
    public function testBothAttributePathsIdentifyInvalidMethods(string $interface, string $method, string $reason): void
    {
        $parser = new AttributeParser();
        $draft = (new MapperXmlParser())->parseDraft('<mapper namespace="App\Report"/>');
        foreach ([
            fn() => $parser->parseDraft($interface),
            fn() => $parser->collectInto($draft, $interface),
        ] as $parse) {
            try {
                $parse();
                self::fail('Invalid method was accepted.');
            } catch (MappingException $error) {
                self::assertStringContainsString("{$interface}::{$method}()", $error->description);
                self::assertStringContainsString($reason, $error->description);
                self::assertSame($method, $error->statementId);
                self::assertNull($error->xmlLine);
            }
        }
    }

    /** @dataProvider hybridCompilation */
    public function testHybridDuplicateStatementIdThrows(bool $partial): void
    {
        $compiler = new MappingCompiler();
        $interface = HybridDuplicateRepository::class;
        $xml = MapperXmlDocument::readFile(self::XML_PATH);
        try {
            if ($partial) {
                $draft = (new MapperXmlParser())->parseDraft($xml, $interface, true);
                $compiler->validateDraft($draft);
                (new AttributeParser())->collectInto($draft, $interface);
            } else {
                $compiler->compileXml($xml, $interface, hybrid: new Mapper('App\HybridDup'));
            }
            self::fail('The attribute must not replace an XML statement.');
        } catch (MappingException $error) {
            self::assertStringContainsString($interface . '::search()', $error->description);
            self::assertStringContainsString("Statement 'search' is already defined in XML", $error->description);
            self::assertNull($error->xmlLine);
            self::assertStringNotContainsString('XML line', $error->getMessage());
        }
    }

    public function testHybridMethodWithoutAttributeSkipped(): void
    {
        $mapper = $this->hybrid(HybridOrderRepository::class);

        $statements = $mapper->getStatements();
        // Only 3 statements: search (XML) + countAll + create (attributes)
        $this->assertCount(3, $statements);
    }

    public function testAttributeGroupCannotLeaveTheDraftHalfMerged(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(
            '<mapper namespace="App\HybridChecks"><select id="existing" resultType="int">SELECT 77</select></mapper>',
        );
        $statements = $draft->mapper->getStatements();
        $parser = new AttributeParser();
        foreach ([1, 2] as $attempt) {
            try {
                $parser->collectInto($draft, HybridChecks::class);
                self::fail('Conflicting group merged.');
            } catch (MappingException $error) {
                self::assertStringContainsString("Statement 'existing' is already defined in XML", $error->getMessage());
            }
            self::assertNull($draft->mapper->getInterface());
            self::assertSame($statements, $draft->mapper->getStatements());
        }
        $mapping = (new MappingCompiler())->compileAttributes(HybridChecks::class);
        self::assertSame('SELECT COUNT(*) FROM words WHERE code<trim (label)', $mapping->select('countWords')->sql->primary->sql);
    }

    public function testHybridReturnTypesApplied(): void
    {
        $mapper = $this->hybrid(HybridOrderRepository::class);

        $countAll = $mapper->getStatement('countAll');
        $this->assertNotNull($countAll);
        $this->assertSame('int', $countAll->getReturnType());

        $create = $mapper->getStatement('create');
        $this->assertNotNull($create);
        $this->assertSame('void', $create->getReturnType());
    }
}
