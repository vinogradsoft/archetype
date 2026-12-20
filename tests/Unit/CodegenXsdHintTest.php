<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CodegenXsdHintTest extends TestCase
{
    public static function namespaces(): iterable
    {
        yield 'one segment' => ['Reports', 'Reports'];
        yield 'digits' => ['App_2\Daily3', 'App_2\Daily3'];
        yield 'outer whitespace and separators' => [' &#9;\\\\App\Reports\\\\&#10; ', 'App\Reports'];
        yield 'empty' => ['', null];
        yield 'whitespace' => ['  &#13;', null];
        yield 'only separators' => ['\\\\', null];
        yield 'empty segment' => ['App\\\\Reports', null];
        yield 'hyphen' => ['App\Bad-Name', null];
        yield 'numeric start' => ['App\2Daily', null];
        yield 'inner whitespace' => ['App\ Daily', null];
        yield 'newline before separator' => ['App&#10;\Daily', null];
        yield 'space inside separators' => ['\ App\Daily\\', null];
    }

    /** @dataProvider namespaces */
    public function testNamespaceGrammarAgreesWithTheParser(string $value, ?string $expected): void
    {
        // XSD checks the spelling in one document. Only PHP normalizes the generated names
        // and detects collisions with other inputs, including attributed interfaces.
        $xml = '<mapper namespace="' . $value . '"/>';
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml, LIBXML_NONET));
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertSame($expected !== null, $doc->schemaValidate($this->rootPath('resources/xsd/mapper-v1.xsd')));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if ($expected === null) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('Invalid namespace');
        }
        self::assertSame($expected, (new MapperXmlParser())->parseDraft($xml)->mapper->getNamespace());
    }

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
        $parser = new MappingCompiler();
        $path = $this->rootPath('tests/fixtures/xml/codegen/codegen-user-xsd.xml');

        $this->assertFileExists($path);
        $mapper = $parser->validateFile($path);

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

    public static function batchOperations(): iterable
    {
        yield ['insert'];
        yield ['update'];
        yield ['delete'];
    }

    /** @dataProvider batchOperations */
    public function testBatchExamplesResolveTheirWriteStatements(string $operation): void
    {
        $doc = new \DOMDocument();
        $path = $this->rootPath("tests/fixtures/xml/examples/owned-{$operation}-batch.xml");
        self::assertTrue($doc->load($path, LIBXML_NONET));
        self::assertTrue($doc->schemaValidate($this->rootPath('resources/xsd/mapper-v1.xsd')));

        // The examples leave the application interface to the reader. Only PHP checks
        // references from the result maps, which can also be satisfied by other inputs.
        $doc->documentElement->removeAttribute('interface');
        $mapper = (new MappingCompiler())->validateXml($doc->saveXML());
        self::assertNotNull($mapper->getStatement($operation . 'Project'));
        self::assertNotNull($mapper->getStatement($operation . 'ProjectsBatch'));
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
