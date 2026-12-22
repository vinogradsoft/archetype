<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;
use Test\Support\ProjectRoot;

interface XsdReturningRow
{
    public function put(): ?array;
}

final class CodegenXsdHintTest extends TestCase
{
    public function testLookupIsAnExplicitChoiceOnASelect(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-user-entity-cache.xml');
        foreach (['primaryKey', 'cache'] as $role) {
            $source = str_replace('lookup="primaryKey"', 'lookup="' . $role . '"', $xml);
            $this->assertSchema($source, true);
            self::assertSame($role === 'primaryKey', (new MappingCompiler())->compileXml($source)->statement('getUser')->reuseIdentity);
        }
        $invalid = str_replace('lookup="primaryKey"', 'lookup="auto"', $xml);
        $this->assertSchema($invalid, false);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Unknown lookup on select 'getUser'");
        (new MappingCompiler())->compileXml($invalid);
    }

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
        $this->assertSchema($xml, $expected !== null);
        if ($expected === null) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('Invalid namespace');
        }
        self::assertSame($expected, (new MapperXmlParser())->parseDraft($xml)->mapper->getNamespace());
    }

    public static function memberNames(): iterable
    {
        foreach (['result', 'association'] as $element) {
            foreach (['name', 'a.b', 'name&#10;'] as $property) {
                yield "$element $property" => [$element, $property];
            }
        }
    }

    /** @dataProvider memberNames */
    public function testMemberNamesAreIdentifiersWhileBindingsMayUsePaths(string $element, string $property): void
    {
        $attr = $element === 'result' ? 'column="label"' : 'resultMap="Child" columnPrefix="c_"';
        $xml = <<<XML
            <mapper namespace="App\Names">
              <resultMap id="Child" type="App\Child"><id property="id" column="id"/></resultMap>
              <resultMap id="ParentMap" type="App\Owner">
                <id property="id" column="id"/>
                <{$element} property="{$property}" {$attr}/>
              </resultMap>
              <select id="byId" resultType="array">SELECT * FROM owners WHERE id = #{a.b}</select>
            </mapper>
            XML;
        $this->assertSchema($xml, $property === 'name');
        if ($property !== 'name') {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage($property === 'a.b' ? 'Nested property paths' : 'Invalid');
        }
        $mapping = (new MappingCompiler())->validateXml($xml);
        self::assertSame(['a.b'], $mapping->getStatement('byId')->inputs->params);
    }

    public static function interfaces(): iterable
    {
        yield ['', true];
        yield [XsdReturningRow::class, true];
        yield ['\\' . XsdReturningRow::class, true];
        yield ['0', false];
        yield ['App\\1User', false];
        yield ['App\\User\\', false];
    }

    /** @dataProvider interfaces */
    public function testMapperInterfaceSpelling(string $name, bool $valid): void
    {
        // Only PHP can check an interface's existence and apply an explicit compiler override.
        $xml = '<mapper namespace="Probe" interface="' . $name . '"/>';
        $this->assertSchema($xml, $valid);
        if (!$valid) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('Invalid interface');
        }
        $draft = (new MapperXmlParser())->parseDraft($xml);
        self::assertSame($name !== '', $draft->mapper->getInterface() !== null);
    }

    public static function hydrationAttributes(): iterable
    {
        $xml = <<<'XML'
            <mapper namespace="Probe" constructor="none">
              <resultMap id="Station" type="Test\Support\WeatherStation" constructor=" auto ">
                <id property="id" column="id" cast="int"/>
                <result property="temperature" column="t" cast=" strict:float "/>
              </resultMap>
              <embeddableMap id="Part" type="App\Part" constructor="none">
                <result property="status" column="s" cast="enum:\App\Status::fromDb"/>
              </embeddableMap>
              <propertyMap id="Input" type="App\Input">
                <property name="code" cast="class:App\Code"/>
              </propertyMap>
            </mapper>
            XML;
        yield 'casts and modes' => [$xml, null];
        foreach ([
            'int' => 'integer', ' strict:float ' => 'strict:strict:int',
            'enum:\App\Status::fromDb' => 'enum:App\Status::', 'class:App\Code' => 'class:App\\Code::from-db',
        ] as $valid => $invalid) {
            yield $invalid => [str_replace('cast="' . $valid . '"', 'cast="' . $invalid . '"', $xml), 'Unsupported cast'];
        }
        foreach (['mapper', 'resultMap', 'embeddableMap'] as $tag) {
            yield $tag => [preg_replace('/(<' . $tag . ' [^>]*constructor=")[^"]+/', '$1skip', $xml), 'constructor'];
        }
    }

    /** @dataProvider hydrationAttributes */
    public function testHydrationAttributesAgreeWithTheCompiler(string $xml, ?string $error): void
    {
        $this->assertSchema($xml, $error === null);
        if ($error !== null) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage($error);
        }
        (new MappingCompiler())->validateXml($xml);
    }

    public function testPhpChecksReservedClassNamesBeyondTheSchemaGrammar(): void
    {
        $xml = '<mapper namespace="Probe"><resultMap id="M" type="App\Record">'
            . '<id property="id" column="id" cast="class:App\int"/></resultMap></mapper>';
        $this->assertSchema($xml, true);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Unsupported cast');
        (new MappingCompiler())->validateXml($xml);
    }

    public static function optionalStatements(): iterable
    {
        $insert = 'INSERT INTO items(n) VALUES(1)';
        yield 'returning *' => ['<insert id="put" returning="*">' . $insert . '</insert>', null, XsdReturningRow::class];
        foreach (['t.id', ' id ', ''] as $value) {
            yield 'returning ' . $value => ['<insert id="put" returning="' . $value . '">' . $insert . '</insert>', null];
        }
        yield 'mixed case after' => [
            '<insert id="put">' . $insert . '<selectKey order="aFtEr" resultType="int">SELECT 1</selectKey></insert>', null,
        ];
        yield 'scalar value' => ['<select id="read" resultType="float">SELECT 1.5</select>', null];
        yield 'invalid returning' => ['<insert id="put" returning="0">' . $insert . '</insert>', 'Invalid returning value: 0'];
        yield 'invalid order' => [
            '<insert id="put">' . $insert . '<selectKey order="0">SELECT 1</selectKey></insert>', 'Unsupported selectKey order: 0',
        ];
        yield 'invalid key type' => [
            '<insert id="put">' . $insert . '<selectKey resultType="0">SELECT 1</selectKey></insert>', 'Unsupported selectKey resultType: 0',
        ];
        yield 'invalid scalar type' => ['<select id="read" resultType="0">SELECT 1</select>', 'Unsupported select resultType: 0'];
    }

    /** @dataProvider optionalStatements */
    public function testOptionalStatementValuesAgreeWithTheCompiler(
        string $statement,
        ?string $error,
        ?string $interface = null
    ): void
    {
        $xml = '<mapper namespace="Probe">' . $statement . '</mapper>';
        $this->assertSchema($xml, $error === null);
        if ($error !== null) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage($error);
        }
        (new MappingCompiler())->validateXml($xml, $interface);
    }

    private function assertSchema(string $xml, bool $valid): void
    {
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml, LIBXML_NONET));
        $previous = libxml_use_internal_errors(true);
        try {
            self::assertSame($valid, $doc->schemaValidate(ProjectRoot::path('resources/xsd/mapper-v1.xsd')));
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function testControlTagGrammar(): void
    {
        $schema = ProjectRoot::path('resources/xsd/mapper-v1.xsd');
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
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-xsd.xml');
        $doc = new \DOMDocument();
        self::assertTrue($doc->load($path, LIBXML_NONET));
        $location = $doc->documentElement->getAttributeNS(
            'http://www.w3.org/2001/XMLSchema-instance',
            'noNamespaceSchemaLocation'
        );
        $schema = ProjectRoot::path('resources/xsd/mapper-v1.xsd');
        self::assertSame($schema, realpath(dirname($path) . '/' . $location));
        self::assertTrue($doc->schemaValidate($schema));
    }

    public function testParserAcceptsNoNamespaceSchemaLocationHint(): void
    {
        $parser = new MappingCompiler();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-xsd.xml');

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
        self::assertTrue($doc->load(ProjectRoot::path('tests/fixtures/xml/' . $fixture), LIBXML_NONET));
        self::assertTrue($doc->schemaValidate(ProjectRoot::path('resources/xsd/mapper-v1.xsd')));
    }

    /** @return iterable<string, array{string}> */
    public static function mapperExamples(): iterable
    {
        yield 'property map' => ['codegen/codegen-user-propertymap.xml'];
        yield 'constructor arguments' => ['codegen/codegen-user-constructor-explicit.xml'];
        yield 'strict and enum' => ['codegen/codegen-user-resultmap-enum-strict-cast.xml'];
        yield 'class method' => ['codegen/codegen-user-resultmap-class-cast.xml'];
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
        $path = ProjectRoot::path("tests/fixtures/xml/examples/owned-{$operation}-batch.xml");
        self::assertTrue($doc->load($path, LIBXML_NONET));
        self::assertTrue($doc->schemaValidate(ProjectRoot::path('resources/xsd/mapper-v1.xsd')));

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
        $schema = ProjectRoot::path('resources/xsd/mapper-v1.xsd');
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
}
