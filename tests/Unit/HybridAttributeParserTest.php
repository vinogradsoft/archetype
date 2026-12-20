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
use PHPUnit\Framework\TestCase;
use Test\Support\Interfaces\HybridDuplicateRepository;
use Test\Support\Interfaces\HybridOrderRepository;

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
