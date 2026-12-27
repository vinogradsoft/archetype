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

    public static function queryColumns(): iterable
    {
        yield 'qualified' => ['<criteria id="C" resultMap="M"><field name="id" column="db.t.id" ops="eq"/></criteria>', true];
        yield 'expression' => ['<criteria id="C" resultMap="M"><field name="n" column="lower(name)" ops="eq"/></criteria>', false];
        yield 'ordered' => ['<criteria id="C" resultMap="M"><sort name="n" column="name DESC"/></criteria>', false];
        yield 'list' => ['<pagination id="P" mode="keyset"><field name="id" column="id, t.id"/></pagination>', false];
        yield 'projection' => ['<projection id="P"><field name="n" column="t.name AS n"/></projection>', false];
        yield 'count' => ['<projection id="P"><count name="n" column="*"/></projection>', true];
        yield 'count name' => ['<projection id="P"><count name="n" column="t.id"/></projection>', true];
        yield 'sum' => ['<projection id="P"><sum name="n" column="*"/></projection>', false];
    }

    public function testOnlyTheCompilerChecksOperatorWordsInQueryColumns(): void
    {
        $xml = '<mapper namespace="Probe"><criteria id="C" resultMap="M"><sort name="n" column="oR"/></criteria></mapper>';
        // The editor hints cover spelling. SQL clause and operator words are maintained in SqlIdentifiers.
        $this->assertSchema($xml, true);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Invalid column');
        (new MapperXmlParser())->parseDraft($xml);
    }

    public function testOnlyTheCompilerCanCompareAliasesWithAQualifiedPolicyColumn(): void
    {
        $xml = <<<'XML'
            <mapper namespace="App\Docs" tenantColumn="docs.org" tenantParam="tenant">
              <resultMap id="Doc" type="App\Doc">
                <id property="tenantId" column="ORG"/>
                <result property="copy" column="org"/>
              </resultMap>
            </mapper>
            XML;
        // XSD 1.0 unique compares literal column values. The compiler also knows the mapper's policy.
        $this->assertSchema($xml, true);
        $this->assertSchema(str_replace('column="ORG"', 'column="org"', $xml), false);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Duplicate policy column 'org'");
        (new MappingCompiler())->validateXml($xml);
    }

    /** @group security */
    public function testOnlyTheCompilerCanCompareActivePolicyArguments(): void
    {
        $xml = <<<'XML'
            <mapper namespace="App\Docs" tenantColumn="org_id" tenantParam="__scope" globalFilter="active = #{__scope}">
              <select id="read" resultType="array">SELECT id FROM docs</select>
            </mapper>
            XML;
        // XSD 1.0 cannot resolve SQL paths or decide which inherited filters apply to a method.
        $disabled = str_replace('<select ', '<select applyGlobalFilter="false" ', $xml);
        $this->assertSchema($disabled, true);
        $this->assertSchema($xml, true);
        $compiler = new MappingCompiler();
        self::assertSame(['p__scope' => '__scope'], $compiler->compileXml($disabled)->select('read')->sql->primary->bindings);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("parameter '__scope'");
        $compiler->validateXml($xml);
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
        yield 'mapper access' => [
            '<mapper namespace="Probe" name=" A " readAccess=" getter " assign="setter" tenantColumn="t.owner" tenantParam=" tenant "/>',
            null,
        ];
        foreach (['maxDepth="1"', 'writeAccess="get"', 'readAccess="setter"', 'assign="mixed"', 'tenantColumn="a..b"'] as $attrs) {
            yield $attrs => ['<mapper namespace="Probe" ' . $attrs . '/>', explode('=', $attrs)[0]];
        }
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
        yield 'conflict columns' => [
            '<insert id="put" upsert="pg" upsertConflict=" org_id ,&#9;n " upsertUpdate=" ">' . $insert . '</insert>', null,
        ];
        yield 'invalid conflict target' => [
            '<insert id="put" upsert="pg" upsertConflict="items.n">' . $insert . '</insert>', 'Invalid identifier',
        ];
        yield 'empty update component' => [
            '<insert id="put" upsert="pg" upsertConflict="n" upsertUpdate="n,,v">' . $insert . '</insert>', 'Invalid identifier',
        ];
        yield 'empty conflict component' => [
            '<insert id="put" upsert="pg" upsertConflict="n, ">' . $insert . '</insert>', 'Invalid identifier',
        ];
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

    public function testOnlyTheCompilerCanRelateTheSelectedTargetToTheMapperTenant(): void
    {
        $xml = <<<'XML'
<mapper namespace="Probe" tenantColumn="org_id" tenantParam="org">
  <insert id="put" upsert="pg" upsertConflict="n" upsertUpdate="v">
    INSERT INTO items(n,v) VALUES (#{n},#{v})
  </insert>
</mapper>
XML;
        // XSD 1.0 validates each list, PHP checks the effective scope across elements and profiles.
        $this->assertSchema($xml, true);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("tenantColumn 'org_id' in upsertConflict");
        (new MappingCompiler())->validateXml($xml);
    }

    /** @group security */
    public function testOnlyTheCompilerCanCompareUpsertUpdatesWithCreationColumns(): void
    {
        $source = file_get_contents(ProjectRoot::path('tests/fixtures/xml/examples/tenant-upsert.xml'));
        $xml = str_replace('upsertUpdate="note,updated_by"', 'upsertUpdate="note,updated_by,CREATED_BY"', $source);
        // XSD 1.0 checks the list syntax. Only PHP can match its members to the mapper's audit roles.
        $this->assertSchema($xml, true);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("auditCreatedByColumn 'created_by' from upsertUpdate in 'put'");
        (new MappingCompiler())->validateXml($xml);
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
        yield 'explicit write parameter' => ['codegen/codegen-write-input.xml'];
        yield 'object input' => ['examples/write-argument.xml'];
        yield 'bounded ancestors' => ['examples/ancestor-read.xml'];
        yield 'shared paths' => ['codegen/codegen-shared-read.xml'];
        yield 'mixed keyset order' => ['codegen/codegen-pagination-mixed.xml'];
        yield 'multiple write operations per map' => ['codegen/codegen-jti.xml'];
        yield 'constructor arguments' => ['codegen/codegen-user-constructor-explicit.xml'];
        yield 'strict and enum' => ['codegen/codegen-user-resultmap-enum-strict-cast.xml'];
        yield 'class method' => ['codegen/codegen-user-resultmap-class-cast.xml'];
        yield 'upsert dialects' => ['codegen/codegen-bulk-upsert.xml'];
        yield 'upsert with a cached collection' => ['codegen/codegen-collection-upsert.xml'];
        yield 'tenant upsert example' => ['examples/tenant-upsert.xml'];
        yield 'managed batch with entity, collection and query caches' => ['examples/cache-writes.xml'];
        yield 'projection' => ['codegen/codegen-projection.xml'];
        yield 'index' => ['schema/schema-basic.xml'];
    }

    public function testWriteReferencesAreIdentifiersAndPhpResolvesTheirTypes(): void
    {
        // Only the compiler knows the selected method signature and definitions from merged files.
        $maps = '<propertyMap id="Fields" type="App\Entry"/><writeMap id="Storage" type="App\Entry" propertyMap="Fields"/>';
        foreach (['insert', 'update', 'delete'] as $kind) {
            $sql = match ($kind) {
                'insert' => 'INSERT INTO entries VALUES (#{row.id})',
                'update' => 'UPDATE entries SET active=0 WHERE id=#{row.id}',
                'delete' => 'DELETE FROM entries WHERE id=#{row.id}',
            };
            $xml = <<<XML
                <mapper namespace="App\Entries">{$maps}
                  <{$kind} id="save" writeMap="Storage" writeParam="row">{$sql}</{$kind}>
                </mapper>
                XML;
            $this->assertSchema($xml, true);
            (new MappingCompiler())->compileXml($xml);
            $padded = str_replace(
                ['propertyMap="Fields"', 'writeMap="Storage"', 'writeParam="row"'],
                ['propertyMap=" Fields "', 'writeMap=" Storage "', 'writeParam=" row "'],
                $xml,
            );
            (new MappingCompiler())->compileXml($padded);
            $this->assertSchema($padded, true);
            foreach (['propertyMap="Fields"', 'writeParam="row"', 'writeMap="Storage"'] as $reference) {
                $invalid = str_replace($reference, substr($reference, 0, -1) . '-bad"', $xml);
                $this->assertSchema($invalid, false);
                try {
                    (new MappingCompiler())->validateXml($invalid);
                    self::fail("Invalid reference accepted for {$reference}");
                } catch (MappingException $error) {
                    self::assertStringContainsString('-bad', $error->description);
                }
            }
        }
    }

    public static function resultMapSyntax(): iterable
    {
        yield 'write operations skip empty list entries' => ['<resultMap id="M" type="Note" insert=", a, ,b," delete=",,"/>', true];
        // TableSchemaParser interprets database column options only when the enclosing map declares a table.
        yield 'inactive table options' => ['<resultMap id="M" type="Note"><id property="id" column="id" nullable="1"/></resultMap>', true];
        $map = '<resultMap id="M" type="Note" constructor="explicit">%s</resultMap>';
        $field = '<id property="id" column="id" readAccess="getter" getter=" readId "/>';
        $ctor = '<constructor><arg property="id"/></constructor>';
        $cases = '<discriminator column="kind"><case value="1" resultMap="Other"/></discriminator>';
        yield 'constructor first' => [sprintf($map, $ctor . $field . $cases), true];
        yield 'discriminator first' => [sprintf($map, $cases . $field . $ctor), true];
        yield 'two constructors' => [sprintf($map, $ctor . $field . $ctor), false];
        yield 'two discriminators' => [sprintf($map, $cases . $ctor . $field . $cases), false];
        yield 'duplicate argument' => [sprintf($map, $field . str_replace('</constructor>', '<arg property="id"/></constructor>', $ctor)), false];
        yield 'unknown argument' => [sprintf($map, $field . str_replace('"id"', '"other"', $ctor)), false];
        yield 'argument targeting embedded value' => [sprintf($map, '<embeddable map="Child" property="id"/>' . $ctor), true];
        foreach (['maxDepth="1"', 'idStrategy="native"', 'persistMissingId="update"', 'readAccess="auto"'] as $attrs) {
            yield 'resultMap ' . $attrs => ['<resultMap id="M" type="Note" ' . $attrs . '/>', false];
        }
        foreach ([
            ['writeAccess="setter" setter=" putId " assign="setter"', true],
            ['assign="mixed" readAccess="reflection"', true],
            ['setter="set-id" writeAccess="setter"', false],
            ['maxDepth="1"', false],
            ['required="true"', false],
            ['readAccess="property"', false],
        ] as [$attrs, $accepted]) {
            yield 'result ' . $attrs => ['<resultMap id="M" type="Note"><result property="a" column="a" ' . $attrs . '/></resultMap>', $accepted];
        }
        $embedded = '<embeddableMap id="Part" type="Part" writeAccess="mixed">%s</embeddableMap>';
        $part = '<result property="v" column="v" required="TRUE"/>';
        yield 'required embedded field' => [sprintf($embedded, $part), true];
        yield 'embedded duplicate' => [sprintf($embedded, $part . $part), false];
        yield 'embedded duplicate column' => [sprintf($embedded, $part . '<result property="a" column="v"/>'), false];
        yield 'embedded database field' => [sprintf($embedded, '<result property="v" column="v" dbType="int"/>'), false];
        yield 'duplicate embeddable map' => [str_repeat(sprintf($embedded, $part), 2), false];
        yield 'database field spelling' => ['<resultMap id="M" type="Note" table="note"><id property="id" column="id" dbType="int" generated="1"/>'
            . '<index columns="id" unique="TRUE"/></resultMap>', true];
        $result = '<resultMap id="R" type="Note">%s</resultMap>';
        yield 'duplicate result column' => [sprintf($result, '<id property="id" column="id"/><result property="a" column="id"/>'), false];
        yield 'duplicate discriminator case' => [sprintf($result,
            '<discriminator column="kind"><case value="a" resultMap="A"/><case value="a" resultMap="B"/></discriminator>'
        ), false];
        yield 'no discriminator case' => [sprintf($result, '<discriminator column="kind"/>'), false];
        yield 'unknown discriminator default' => [sprintf($result,
            '<discriminator column="kind" default="unknown"><case value="a" resultMap="A"/></discriminator>'
        ), false];
        yield 'mixed case result secret' => [sprintf($result,
            '<result property="token" column="v" converter="App\Token" secret="TRUE"/>'
        ), true];
    }

    public static function bindingSyntax(): iterable
    {
        yield 'write field' => ['<writeMap id="W" type="\App\Note"><field property="title" column="t" write=" update "/></writeMap>', true];
        yield 'missing column' => ['<writeMap id="W" type="Note"><field property="title"/></writeMap>', false];
        yield 'criteria field in a write' => ['<writeMap id="W" type="Note"><field name="title" column="t"/></writeMap>', false];
        $write = '<writeMap id="W" type="Note"><field property="a" column="t"/>%s</writeMap>';
        yield 'duplicate column' => [sprintf($write, '<field property="b" column="t"/>'), false];
        yield 'duplicate path' => [sprintf($write, '<embeddable property="a" map="E"/>'), false];
        yield 'bad write mode' => ['<writeMap id="W" type="Note"><field property="a" column="t" write="save"/></writeMap>', false];
        yield 'bad class' => ['<writeMap id="W" type="App\0Note"/>', false];
        yield 'map access' => ['<propertyMap id="P" type="Note" access="auto"/>', true];
        yield 'bad map access' => ['<propertyMap id="P" type="Note" access="private"/>', false];
        yield 'duplicate property' => ['<propertyMap id="P" type="Note"><property name="a"/><property name="a"/></propertyMap>', false];
        yield 'duplicate bind' => ['<select id="s"><bind name="a" value="1"/><bind name="a" value="2"/>SELECT #{a}</select>', false];
        yield 'dynamic key' => ['<insert id="i">INSERT INTO t VALUES(1)<selectKey><if test="ready">SELECT 1</if></selectKey></insert>', false];
        yield 'key outside insert' => ['<update id="u">UPDATE t SET n=2<selectKey>SELECT 1</selectKey></update>', false];
        yield 'duplicate key statement' => [
            '<insert id="i"><selectKey>SELECT 1</selectKey>INSERT INTO t VALUES(1)<selectKey>SELECT 2</selectKey></insert>',
            false,
        ];
        foreach ([
            ['access="method" method=" token " converter=" \App\Token " secret=" TrUe "', true],
            ['access="reflection" secret="0"', true],
            ['access="invalid"', false],
            ['secret="yes"', false],
            ['converter="Some-Name"', false],
        ] as [$options, $accepted]) {
            yield $options => ['<propertyMap id="P" type="Note"><property name="a" ' . $options . '/></propertyMap>', $accepted];
        }
        yield 'unknown bulk flag' => ['<delete id="d" bulk="true">DELETE FROM t WHERE id=#{id}</delete>', false];
        yield 'invalid bulk parameter' => ['<delete id="d" bulkParam="bad-name">DELETE FROM t WHERE id=#{id}</delete>', false];
        yield 'unknown write attribute' => ['<update id="u" writePram="x">UPDATE t SET n=1</update>', false];
        yield 'write on select' => ['<select id="s" writeMap="W" resultType="int">SELECT 1</select>', false];
    }

    public static function relationSyntax(): iterable
    {
        foreach ([
            ['column="id" batch="1" selectBatchId=" batchLoad " batchParam=" ids " maxDepth=" 02 "', true],
            ['column="{ a = first, b = second }" lazy="FaLsE" fetchProfile="p, q"', true],
            ['column="id" lazy="1" collectionClass=" \ArrayObject " backref=" parent "', true],
            ['column="id" cacheUsage="CACHE-read only" cacheRegion="notes"', true],
            ['column="id" cacheUsage="partial"', false],
            ['column="id" batch="true" batchPositionColumn=" list_pos "', true],
            ['column="id" keyComparison="exactInteger"', true],
            ['column="id" keyComparison="Integer"', false],
            ['column="id" batch="true" batchPositionColumn="p.list_pos"', false],
            ['column="id" batch="true" batchPositionColumn=""', false],
            ['column="id" batch="yes"', false],
            ['column="id" lazy="on"', false],
            ['column="id" batch="true" batchParam="id.list"', false],
            ['column="id" backref="a.id"', false],
            ['column="id" collectionClass="0Collection"', false],
            ['column="id" maxDepht="1"', false],
            ['column="id" fetchProfile="p, bad-name"', false],
            ['column="{a=id,}"', false],
        ] as [$options, $accepted]) {
            yield $options => ['<resultMap id="Note" type="Note"><id property="id" column="id"/>'
                . '<collection property="items" select="load" ' . $options . '/></resultMap>', $accepted];
        }
    }

    /**
     * @dataProvider resultMapSyntax
     * @dataProvider bindingSyntax
     * @dataProvider relationSyntax
     * @dataProvider queryColumns
     */
    public function testLocalBindingAndRelationSyntaxMatchesPhp(string $body, bool $accepted): void
    {
        $xml = '<mapper namespace="Test\Hints">' . $body . '</mapper>';
        // Parse without resolving references. The methods and maps can be supplied by another input.
        try {
            (new MapperXmlParser())->parseDraft($xml, fetchProfile: 'p');
            self::assertTrue($accepted, 'Unexpectedly parsed: ' . $body);
        } catch (MappingException $error) {
            self::assertFalse($accepted, $error->getMessage());
        }
        $this->assertSchema($xml, $accepted);
    }

    public static function integerLimits(): iterable
    {
        yield 'batch chunk' => ['batchChunk', <<<'XML'
            <mapper namespace="App\Tree">
              <resultMap id="Node" type="App\Node">
                <id property="id" column="id"/>
                <collection property="items" column="id" select="load" batch="true" batchChunk="02"/>
              </resultMap>
            </mapper>
            XML];
        yield 'query TTL' => ['cacheTtl', <<<'XML'
            <mapper namespace="App\Tree">
              <select id="load" resultType="array" cacheTtl="02">SELECT 1</select>
            </mapper>
            XML];
    }

    /** @dataProvider integerLimits */
    public function testPositiveLimitsDoNotSilentlySaturateAtThePlatformMaximum(string $name, string $xml): void
    {
        $parser = new MapperXmlParser();
        $parser->parseDraft($xml);
        $this->assertSchema($xml, true);
        foreach ([PHP_INT_MAX . '0', '0', '-1', '+2', '1.5'] as $value) {
            $invalid = str_replace('02', $value, $xml);
            try {
                $parser->parseDraft($invalid);
                self::fail("Invalid {$name} accepted: {$value}");
            } catch (MappingException $error) {
                self::assertStringContainsString($name, $error->description);
            }
            $this->assertSchema($invalid, PHP_INT_SIZE < 8 && $value === PHP_INT_MAX . '0');
        }
    }

    public function testSecondaryReadDepthIsAPositiveIntegerForBothRelationKinds(): void
    {
        foreach (['association', 'collection'] as $kind) {
            $xml = <<<XML
                <mapper namespace="App\Tree">
                  <resultMap id="Node" type="App\Node">
                    <id property="id" column="id"/>
                    <{$kind} property="related" column="parent" select="load" maxDepth="02"/>
                  </resultMap>
                </mapper>
                XML;
            $this->assertSchema($xml, true);
            $map = (new MapperXmlParser())->parseDraft($xml)->mapper->getResultMap('Node');
            $relations = [...$map->getAssociations(), ...$map->getCollections()];
            self::assertSame(2, $relations[0]->getMaxDepth());
            // The schema covers 64-bit PHP. PHP also checks a narrower platform's limit and the effective load mode.
            foreach (['', '0', '00', '+1', '-2', '2.5', '1e2', 'two', PHP_INT_MAX . '0'] as $depth) {
                $invalid = str_replace('02', $depth, $xml);
                $this->assertSchema($invalid, PHP_INT_SIZE < 8 && $depth === PHP_INT_MAX . '0');
                try {
                    (new MapperXmlParser())->parseDraft($invalid);
                    self::fail("Invalid depth accepted for {$kind}");
                } catch (MappingException $error) {
                    self::assertStringContainsString('maxDepth', $error->description);
                }
            }
            foreach (['resultMap="Node"', 'select="load" lazy="true"'] as $load) {
                $invalid = str_replace('select="load"', $load, $xml);
                $this->assertSchema($invalid, true);
                try {
                    (new MapperXmlParser())->parseDraft($invalid);
                    self::fail('Unexpected depth on a join or lazy loader');
                } catch (MappingException $error) {
                    self::assertStringContainsString('maxDepth', $error->description);
                    self::assertSame(4, $error->xmlLine);
                }
            }
        }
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
