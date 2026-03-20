<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;
use Test\Fixtures\Interfaces\HybridDuplicateRepository;
use Test\Fixtures\Interfaces\HybridOrderRepository;

final class HybridAttributeParserTest extends TestCase
{
    private const string XML_PATH = __DIR__ . '/../fixtures/xml/hybrid/hybrid-order-mapper.xml';

    private AttributeParser $attrParser;
    private MapperXmlParser $xmlParser;

    protected function setUp(): void
    {
        $this->attrParser = new AttributeParser();
        $this->xmlParser = new MapperXmlParser();
    }

    public function testHybridMergesXmlAndAttributeStatements(): void
    {
        $mapper = $this->xmlParser->parseFile(self::XML_PATH, HybridOrderRepository::class, true);
        $this->attrParser->parseInto($mapper, HybridOrderRepository::class);

        // XML-defined statement
        $this->assertNotNull($mapper->getStatement('search'));
        // Attribute-defined statements
        $this->assertNotNull($mapper->getStatement('countAll'));
        $this->assertNotNull($mapper->getStatement('create'));
    }

    public function testHybridXmlStatementPreservesResultMap(): void
    {
        $mapper = $this->xmlParser->parseFile(self::XML_PATH, HybridOrderRepository::class, true);
        $this->attrParser->parseInto($mapper, HybridOrderRepository::class);

        $search = $mapper->getStatement('search');
        $this->assertNotNull($search);
        $this->assertSame('OrderMap', $search->getResultMapId());

        // ResultMap itself should be present
        $this->assertNotNull($mapper->getResultMap('OrderMap'));
    }

    public function testHybridAttributeStatementHasCorrectKind(): void
    {
        $mapper = $this->xmlParser->parseFile(self::XML_PATH, HybridOrderRepository::class, true);
        $this->attrParser->parseInto($mapper, HybridOrderRepository::class);

        $countAll = $mapper->getStatement('countAll');
        $this->assertNotNull($countAll);
        $this->assertSame(StatementIr::KIND_SELECT, $countAll->getKind());

        $create = $mapper->getStatement('create');
        $this->assertNotNull($create);
        $this->assertSame(StatementIr::KIND_INSERT, $create->getKind());
    }

    public function testHybridDuplicateStatementIdThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Statement 'search' is already defined in XML");

        $mapper = $this->xmlParser->parseFile(self::XML_PATH, HybridDuplicateRepository::class, true);
        $this->attrParser->parseInto($mapper, HybridDuplicateRepository::class);
    }

    public function testHybridMethodWithoutAttributeSkipped(): void
    {
        $mapper = $this->xmlParser->parseFile(self::XML_PATH, HybridOrderRepository::class, true);
        $this->attrParser->parseInto($mapper, HybridOrderRepository::class);

        $statements = $mapper->getStatements();
        // Only 3 statements: search (XML) + countAll + create (attributes)
        $this->assertCount(3, $statements);
    }

    public function testHybridReturnTypesApplied(): void
    {
        $mapper = $this->xmlParser->parseFile(self::XML_PATH, HybridOrderRepository::class, true);
        $this->attrParser->parseInto($mapper, HybridOrderRepository::class);

        $countAll = $mapper->getStatement('countAll');
        $this->assertNotNull($countAll);
        $this->assertSame('int', $countAll->getReturnType());

        $create = $mapper->getStatement('create');
        $this->assertNotNull($create);
        $this->assertSame('void', $create->getReturnType());
    }
}
