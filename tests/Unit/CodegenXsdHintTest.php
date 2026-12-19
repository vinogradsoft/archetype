<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenXsdHintTest extends TestCase
{
    public function testControlTagGrammar(): void
    {
        $schema = $this->rootPath('resources/xsd/mapper-v1.xsd');
        $bodies = ['formatted' => ['<choose> <!-- ok --><when test="flag"/><otherwise/></choose>
            <bind name="n" value="1"> <!-- ok --> </bind><include refid="scope"> <!-- ok --> </include>']];
        $previous = libxml_use_internal_errors(true);
        try {
            foreach ($bodies + iterator_to_array(CodegenDynamicSqlTest::invalidControlTags()) as $case => [$body]) {
                $doc = new \DOMDocument();
                self::assertTrue($doc->loadXML('<mapper namespace="Probe"><select id="find">' . $body . '</select></mapper>'));
                self::assertSame($case === 'formatted', $doc->schemaValidate($schema), $case);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function testExampleResolvesTheDistributedSchema(): void
    {
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-xsd.xml');
        $doc = new \DOMDocument();
        self::assertTrue($doc->load($path, LIBXML_NONET));
        $location = $doc->documentElement->getAttributeNS(
            'http://www.w3.org/2001/XMLSchema-instance',
            'noNamespaceSchemaLocation'
        );
        $schema = $this->rootPath('resources/xsd/mapper-v1.xsd');
        self::assertSame($schema, realpath(dirname($path) . '/' . $location));
        self::assertTrue($doc->schemaValidate($schema));
    }

    public function testParserAcceptsNoNamespaceSchemaLocationHint(): void
    {
        $parser = new MapperXmlParser();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-xsd.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);

        $this->assertSame('Archetype\\Codegen\\User\\ExampleUser', $mapper->getNamespace());
        $this->assertNotNull($mapper->getStatement('getUser'));
        $this->assertNotNull($mapper->getStatement('insertUser'));
    }

    /** @dataProvider mapperExamples */
    public function testSchemaAcceptsMappedElements(string $fixture): void
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->load($this->rootPath('tests/fixtures/xml/' . $fixture), LIBXML_NONET));
        self::assertTrue($doc->schemaValidate($this->rootPath('resources/xsd/mapper-v1.xsd')));
    }

    /** @return iterable<string, array{string}> */
    public static function mapperExamples(): iterable
    {
        yield 'property map' => ['codegen/codegen-user-propertymap.xml'];
        yield 'upsert dialects' => ['codegen/codegen-bulk-upsert.xml'];
        yield 'projection' => ['codegen/codegen-projection.xml'];
        yield 'index' => ['schema/schema-basic.xml'];
    }

    public function testSchemaReservesTheWildcardForOtherNamespaces(): void
    {
        $doc = new \DOMDocument();
        $schema = $this->rootPath('resources/xsd/mapper-v1.xsd');
        self::assertTrue($doc->loadXML(
            '<mapper namespace="Example" xmlns:meta="urn:example"><meta:note/></mapper>',
            LIBXML_NONET
        ));
        self::assertTrue($doc->schemaValidate($schema));

        $doc->documentElement->appendChild($doc->createElement('note'));
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertFalse($doc->schemaValidate($schema));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
