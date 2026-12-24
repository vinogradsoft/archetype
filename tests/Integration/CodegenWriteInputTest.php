<?php
declare(strict_types=1);

namespace Test\Integration\WriteInput;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class Payload
{
    public function __construct(public mixed $token, public mixed $label, public mixed $quantity, public mixed $raw) {}
}

interface TokenSource {}
interface OtherSource {}
interface BothSources extends TokenSource, OtherSource {}

class BasePayload implements TokenSource
{
    public function __construct(public mixed $token, public string $quantity = '12') {}
}

final class ChildPayload extends BasePayload {}

interface InheritedWrites
{
    public function typed(ChildPayload $item): void;
    public function dynamic(object $item): void;
}

interface AmbiguousWrites
{
    public function save(BothSources $item): void;
}

final class Label
{
    public static array $calls = [];

    public function to(mixed $value): string
    {
        self::$calls[] = $value;
        return 'label:' . get_debug_type($value);
    }
}

final class Secret
{
    public static array $calls = [];
    public static array $reads = [];

    public function from(mixed $value): string
    {
        self::$reads[] = $value;
        return 'read:' . $value;
    }

    public function to(mixed $value): string
    {
        self::$calls[] = $value;
        return 'stored:' . get_debug_type($value);
    }
}

final class NullableLabel
{
    public static array $calls = [];

    public function to(mixed $value): ?string
    {
        self::$calls[] = $value;
        return $value === null ? null : 'converted:' . count(self::$calls);
    }
}

interface TypedWrites
{
    public function save(Payload $item): void;
}

interface BulkWrites
{
    public function save(iterable $rows): void;
}

interface MixedWrites
{
    public function save(int $owner, array $fields, Payload $item, array $rows): void;
}

interface FieldDirections extends TypedWrites
{
    public function rows(): array;
}

final class Entry
{
    public int $id;
    public string $token;
}

final class StoredToken
{
    public static array $writes = [];

    public function from(string $value): string
    {
        return substr($value, 3);
    }

    public function to(string $value): string
    {
        self::$writes[] = $value;
        return 'db:' . $value;
    }
}

interface Entries
{
    public function find(int $id): ?Entry;
    public function change(Entry $entry): int;
}

final readonly class EntryId implements \Stringable
{
    public function __construct(public string $value) {}
    public function __toString(): string { return $this->value; }

    public static function from(string $value): self
    {
        return new self(strtoupper($value));
    }

    public static function opaque(string $value): object
    {
        return (object)['value' => $value];
    }
}

final class CastEntry
{
    public EntryId $id;

    public function __construct(EntryId $id)
    {
        $this->id = $id->value === 'CTOR' ? new EntryId('OTHER') : $id;
    }

    public function setId(EntryId $id): void
    {
        $this->id = $id->value === 'SET' ? new EntryId('OTHER') : $id;
    }
}

interface CastEntries
{
    public function find(string $id): CastEntry;
}

final class EntryIdConverter
{
    public static array $writes = [];

    public function from(string $value): EntryId
    {
        return EntryId::from($value);
    }

    public function to(EntryId $id): string
    {
        self::$writes[] = $id;
        return strtoupper($id->value);
    }
}

final class KeyedEntry
{
    public int $reads = 0;
    public ?EntryId $override = null;

    public function __construct(public EntryId $id, public string $label) {}

    public function idForWrite(): EntryId
    {
        ++$this->reads;
        return $this->override ?? $this->id;
    }
}

interface KeyedEntries
{
    public function find(string $id): ?KeyedEntry;
    public function save(KeyedEntry $entry): void;
    public function change(KeyedEntry $entry): void;
}

#[Mapper(namespace: 'Test\Generated\HybridInput')]
interface HybridWrites
{
    #[Insert(sql: 'INSERT INTO entries (stored) VALUES (#{item.token})')]
    public function save(?Payload $item): void;
}

/** @group security */
final class CodegenWriteInputTest extends TestCase
{
    private PdoClient $db;
    private ClientRegistry $clients;
    private array $queries = [];
    private string $dataAccess;

    protected function setUp(): void
    {
        Label::$calls = Secret::$calls = Secret::$reads = NullableLabel::$calls = [];
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE entries (stored, label, quantity, raw)');
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->queries[] = [$sql, $params];
        });
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
    }

    private function load(CompiledMapping $mapping): object
    {
        $generated = (new StubGenerator())->generate($mapping);
        $this->dataAccess = $generated->all()[str_replace('\\', '/', $mapping->symbols->dataAccess) . '.php'];
        GeneratedClasses::load($generated);
        $registry = $mapping->symbols->registry;
        return $registry::create($this->clients, new SessionContext());
    }

    private function mapping(bool $typed = false): CompiledMapping
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-write-input.xml'));
        if ($typed) {
            $xml = str_replace('Generated\WriteInput', 'Generated\TypedInput', $xml);
        }
        return (new MappingCompiler())->compileXml($xml, $typed ? TypedWrites::class : null);
    }

    public function testMappedArgumentIsCheckedBeforeAnyWriteEvenWithoutAnInterface(): void
    {
        $mapping = $this->mapping();
        $mapper = $this->load($mapping);
        $dataAccess = $mapping->symbols->dataAccess;
        $fields = ['token' => 'sample', 'label' => 'a', 'quantity' => '2', 'raw' => false];
        foreach ([$mapper, new $dataAccess($this->clients)] as $target) {
            foreach ([$fields, (object)$fields, null, false] as $invalid) {
                try {
                    $target->save($invalid);
                    self::fail('Invalid write argument reached SQL');
                } catch (\TypeError $error) {
                    self::assertStringContainsString(Payload::class, $error->getMessage());
                }
            }
        }
        self::assertSame([], $this->queries);
        self::assertSame([], Secret::$calls);
        self::assertSame([], Label::$calls);
        self::assertSame([], $this->db->select('SELECT * FROM entries'));
    }

    public function testBothSignaturesBindTheSelectedRulesOnceAndKeepNullDistinct(): void
    {
        foreach ([true, false] as $typed) {
            $mapping = $this->mapping($typed);
            $bindings = $mapping->dml('save')->bindings;
            self::assertFalse($bindings->input('item')->type->allowsNull);
            self::assertSame([], $bindings->conversions);
            self::assertTrue($bindings->input('item.stored')->read->canInvokeApplication());
            self::assertTrue($bindings->input('item.quantity')->read->canInvokeApplication());
            self::assertFalse($bindings->input('item.raw')->read->canInvokeApplication());
            $mapper = $this->load($mapping);
            foreach ([null, 0, '0', false] as $value) {
                $this->queries = Label::$calls = Secret::$calls = [];
                $mapper->save(new Payload($value, $value, $value, $value));
                self::assertSame([$value], Secret::$calls);
                self::assertSame([$value], Label::$calls);
                $token = 'stored:' . get_debug_type($value);
                $label = 'label:' . get_debug_type($value);
                self::assertCount(1, $this->queries);
                [$sql, $params] = $this->queries[0];
                self::assertStringContainsString('VALUES (:item__stored, :item__label, :item__quantity, :item__raw)', $sql);
                self::assertSame([
                    'item__stored' => $token, 'item__label' => $label, 'item__quantity' => 0, 'item__raw' => $value,
                ], $params);
                self::assertSame([[
                    'stored' => $token, 'label' => $label, 'quantity' => 0, 'raw' => $value === false ? 0 : $value,
                ]], $this->db->select('SELECT * FROM entries ORDER BY rowid DESC LIMIT 1'));
            }
            self::assertStringContainsString('$item->token', $this->dataAccess);
            self::assertStringNotContainsString('PROPERTY_MAPS', $this->dataAccess);
        }
    }

    public function testDynamicPropertyHasAnExplicitMapAndDistinguishesMissingFromNull(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\DynamicInput" secretConverter="Test\Integration\WriteInput\Secret">
              <propertyMap id="First" type="stdClass"><property name="token" cast="string"/></propertyMap>
              <propertyMap id="Fields" type="stdClass" access="property"><property name="token" secret="true"/></propertyMap>
              <writeMap id="Storage" type="stdClass" propertyMap="Fields"/>
              <insert id="save" writeMap="Storage" writeParam="row">
                INSERT INTO entries (stored) VALUES (#{row.token})
              </insert>
            </mapper>
            XML));
        $mapper->save((object)['token' => null]);
        try {
            $mapper->save(new \stdClass());
            self::fail('Missing mapped property');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("Property 'token' not found", $error->getMessage());
        }
        self::assertSame([null], Secret::$calls);
        self::assertCount(1, $this->queries);
        self::assertSame(['row__token' => 'stored:null'], $this->queries[0][1]);
        self::assertStringNotContainsString('PROPERTY_MAPS', $this->dataAccess);
    }

    public function testExplicitPlainFieldDoesNotInheritTheDefaultConversion(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\PlainInput">
              <propertyMap id="First" type="stdClass">
                <property name="token" converter="Test\Integration\WriteInput\Label"/>
              </propertyMap>
              <propertyMap id="Plain" type="stdClass"><property name="token" access="property"/></propertyMap>
              <writeMap id="Storage" type="stdClass" propertyMap="Plain"/>
              <insert id="save" writeMap="Storage" writeParam="row">
                INSERT INTO entries (stored, label)
                VALUES (#{row.token}, <if test="row.token != null">#{row.token}</if>)
              </insert>
            </mapper>
            XML);
        self::assertSame([], $mapping->dml('save')->bindings->conversions);
        $this->load($mapping)->save((object)['token' => '0']);
        self::assertSame([], Label::$calls);
        self::assertSame([['stored' => '0', 'label' => '0']], $this->db->select('SELECT stored,label FROM entries'));
    }

    public function testUnmappedArrayAndDefaultObjectMapRemainDistinct(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\FreeInput">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" converter="Test\Integration\WriteInput\Label"/>
              </propertyMap>
              <insert id="save">INSERT INTO entries (stored) VALUES (#{item.token})</insert>
            </mapper>
            XML));
        $mapper->save(new Payload(0, '', 1, false));
        foreach ([null, 0, '0', false] as $value) {
            $mapper->save(['token' => $value]);
        }
        try {
            $mapper->save([]);
            self::fail('Missing array key');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString("Key 'token' not found", $error->getMessage());
        }
        self::assertSame([0], Label::$calls);
        self::assertSame(['label:int', null, 0, '0', false], array_column(array_column($this->queries, 1), 'item__token'));
        self::assertSame(['label:int', null, 0, '0', 0], array_column(
            $this->db->select('SELECT stored FROM entries ORDER BY rowid'), 'stored',
        ));
    }

    public function testRepeatedMappedFieldUsesOneConversionAcrossActiveFragmentsAndAliases(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\RepeatedInput">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <writeMap id="Storage" type="Test\Integration\WriteInput\Payload">
                <field property="token" column="stored"/>
              </writeMap>
              <insert id="save" writeMap="Storage" writeParam="item">
                INSERT INTO entries (stored, label, raw) VALUES (
                <choose>
                  <when test="active">#{item.stored}, #{item.token}</when>
                  <otherwise>NULL, NULL</otherwise>
                </choose>,
                <choose>
                  <when test="active and (item.token == null or item.token != null)">#{item.stored}</when>
                  <otherwise>NULL</otherwise>
                </choose>)
              </insert>
            </mapper>
            XML));
        $item = new Payload('hello', '', 1, false);
        try {
            $mapper->save(['token' => 1], false);
            self::fail('Skipped fields must not suppress the root type check');
        } catch (\TypeError) {
            self::assertSame([], $this->queries);
        }
        $mapper->save($item, false);
        self::assertSame([], NullableLabel::$calls);
        $mapper->save($item, true);
        self::assertSame(['hello'], NullableLabel::$calls);
        $item->token = null;
        $mapper->save($item, true);
        self::assertSame(['hello', null], NullableLabel::$calls);
        self::assertSame([
            ['item__stored' => 'converted:1', 'item__token' => 'converted:1'],
            ['item__stored' => null, 'item__token' => null],
        ], array_column(array_slice($this->queries, 1), 1));
        self::assertSame([null, 'converted:1', null], array_column(
            $this->db->select('SELECT raw FROM entries ORDER BY rowid'), 'raw',
        ));
    }

    public function testConversionsKeepTheArgumentAndPropertyNamesSeparate(): void
    {
        // "a.bc" and "ab.c" have the same spelling without the path separator.
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\TwoInputs">
              <propertyMap id="Fields" type="stdClass">
                <property name="bc" converter="Test\Integration\WriteInput\NullableLabel"/>
                <property name="c" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <insert id="save">
                INSERT INTO entries (stored,label,quantity,raw) VALUES
                (#{a.bc}, #{ab.c}, #{a.c}, <if test="a.bc != null">#{a.bc}</if>)
              </insert>
            </mapper>
            XML));
        $mapper->save((object)['bc' => 'first', 'c' => 'third'], (object)['c' => 'second']);
        self::assertSame(['first', 'second', 'third'], NullableLabel::$calls);
        self::assertSame([[
            'stored' => 'converted:1', 'label' => 'converted:2', 'quantity' => 'converted:3', 'raw' => 'converted:1',
        ]], $this->db->select('SELECT * FROM entries'));
    }

    public function testDeclaredAndDynamicInputsUseTheMostSpecificDefaultMap(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\InheritedInput" interface="Test\Integration\WriteInput\InheritedWrites"
                    secretConverter="Test\Integration\WriteInput\Secret">
              <propertyMap id="Fallback" type="Test\Integration\WriteInput\TokenSource">
                <property name="token" converter="Test\Integration\WriteInput\Label"/>
              </propertyMap>
              <propertyMap id="Fields" type="Test\Integration\WriteInput\basePayload">
                <property name="token" secret="true"/>
                <property name="quantity" cast="int"/>
              </propertyMap>
              <propertyMap id="Second" type="Test\Integration\WriteInput\BasePayload">
                <property name="token" access="property"/>
              </propertyMap>
              <propertyMap id="Other" type="Test\Integration\WriteInput\OtherSource">
                <property name="token" access="property"/>
              </propertyMap>
              <insert id="typed">INSERT INTO entries (stored,quantity) VALUES (#{item.token},#{item.quantity})</insert>
              <insert id="dynamic">INSERT INTO entries (stored,quantity) VALUES (#{item.token},#{item.quantity})</insert>
            </mapper>
            XML);
        self::assertSame('Fields', $mapping->dml('typed')->bindings->input('item.token')->read->mapId);
        $mapper = $this->load($mapping);
        $mapper->typed(new ChildPayload('one'));
        $mapper->dynamic(new ChildPayload('two'));
        $mapper->dynamic(new BasePayload('three'));
        $mapper->dynamic(new class implements TokenSource {
            public string $token = 'four';
            public int $quantity = 7;
        });
        $mapper->dynamic((object)['token' => 'plain', 'quantity' => '08']);
        self::assertSame(['one', 'two', 'three'], Secret::$calls);
        self::assertSame(['four'], Label::$calls);
        self::assertSame([12, 12, 12, 7, '08'], array_column(array_column($this->queries, 1), 'item__quantity'));
        self::assertSame(['stored:string', 'stored:string', 'stored:string', 'label:string', 'plain'],
            array_column(array_column($this->queries, 1), 'item__token'));
        try {
            $mapper->dynamic(new class implements BothSources {
                public string $token = 'unmapped';
                public int $quantity = 1;
            });
            self::fail('An ambiguous map must stop the write');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Ambiguous default propertyMap', $error->getMessage());
        }
        self::assertCount(5, $this->queries);
    }

    public function testAmbiguousInheritedMapsForADeclaredTypeFailDuringPlanning(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Ambiguous default propertyMap');
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\AmbiguousInput" interface="Test\Integration\WriteInput\AmbiguousWrites">
              <propertyMap id="First" type="Test\Integration\WriteInput\TokenSource">
                <property name="token" converter="Test\Integration\WriteInput\Secret"/>
              </propertyMap>
              <propertyMap id="Second" type="Test\Integration\WriteInput\OtherSource">
                <property name="token" access="property"/>
              </propertyMap>
              <insert id="save">INSERT INTO entries (stored) VALUES (#{item.token})</insert>
            </mapper>
            XML);
    }

    public function testForeachConversionsAreLocalToEachItemAndAnOuterArgumentIsShared(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\LoopInput">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\BasePayload">
                <property name="token" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <insert id="save">
                INSERT INTO entries (stored,label,raw) VALUES
                <foreach collection="rows" item="row" separator=",">
                  (#{row.token}, <if test="row.token == null or row.token != null">#{row.token},</if> #{common.token})
                </foreach>
              </insert>
            </mapper>
            XML));
        $common = new BasePayload('shared');
        $row = new ChildPayload('first');
        $mapper->save($common, [$row, ['token' => 'plain'], new BasePayload(null), $row]);
        self::assertSame(['first', 'shared', null, 'first'], NullableLabel::$calls);
        self::assertCount(1, $this->queries);
        $rows = $this->db->select('SELECT * FROM entries ORDER BY rowid');
        self::assertSame(['converted:1', 'plain', null, 'converted:4'], array_column($rows, 'stored'));
        self::assertSame(array_column($rows, 'stored'), array_column($rows, 'label'));
        self::assertSame(array_fill(0, 4, 'converted:2'), array_column($rows, 'raw'));
    }

    public function testBulkBindingsChooseTheDefaultMapForEachObjectAndKeepArrayValues(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\BulkInput" interface="Test\Integration\WriteInput\BulkWrites">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\TokenSource">
                <property name="token" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <insert id="save" bulkParam="rows">
                INSERT INTO entries (stored,label) VALUES (#{rows.token}, #{rows.token})
              </insert>
            </mapper>
            XML));
        $item = new ChildPayload('first');
        $mapper->save(new \ArrayIterator([$item, ['token' => false], ['token' => null], $item]));
        self::assertSame(['first', 'first'], NullableLabel::$calls);
        self::assertSame(['converted:1', false, null, 'converted:2'], array_column(array_column($this->queries, 1), 'rows__token'));
        $rows = $this->db->select('SELECT stored,label FROM entries ORDER BY rowid');
        self::assertSame(['converted:1', 0, null, 'converted:2'], array_column($rows, 'stored'));
        self::assertSame(array_column($rows, 'stored'), array_column($rows, 'label'));
    }

    public function testFieldMaskAndPlainLoopValuesDoNotShareAnObjectConversion(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\MixedInput" interface="Test\Integration\WriteInput\MixedWrites">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <insert id="save">
                INSERT INTO entries (raw,stored,label,quantity) VALUES
                <foreach collection="rows" item="row" separator=",">
                  (#{owner}, <choose>
                    <when test="fields.token and item.raw">#{item.token}</when>
                    <otherwise>NULL</otherwise>
                  </choose>, #{row.label}, #{row.label})
                </foreach>
              </insert>
            </mapper>
            XML);
        $conversions = $mapping->statement('save')->bindings->conversions;
        self::assertSame([0], array_keys($conversions));
        self::assertSame(['item.token'], array_keys($conversions[0]));
        $mapper = $this->load($mapping);
        $item = new Payload('shared', '', 0, true);
        $mapper->save(5, [], $item, [['label' => '0']]);
        self::assertSame([], NullableLabel::$calls);
        $mapper->save(6, ['token' => true], $item, [['label' => 0], ['label' => null]]);
        self::assertSame(['shared'], NullableLabel::$calls);
        self::assertSame([
            ['raw' => 5, 'stored' => null, 'label' => '0', 'quantity' => '0'],
            ['raw' => 6, 'stored' => 'converted:1', 'label' => 0, 'quantity' => 0],
            ['raw' => 6, 'stored' => 'converted:1', 'label' => null, 'quantity' => null],
        ], $this->db->select('SELECT raw,stored,label,quantity FROM entries ORDER BY rowid'));
    }

    public function testRepeatedScalarItemsAndIndexesHaveNoConversionSlots(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\ScalarInput">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <insert id="save">
                INSERT INTO entries (stored,label,quantity) VALUES
                <foreach collection="codes" item="token" index="i" separator=",">
                  <bind name="value" value="token"/>
                  <if test="i >= 0 and token != null">(#{token}, #{value}, #{i})</if>
                </foreach>
              </insert>
            </mapper>
            XML);
        self::assertSame([], $mapping->statement('save')->bindings->conversions);
        $this->load($mapping)->save(['first', 'second']);
        self::assertSame([], NullableLabel::$calls);
        self::assertSame([
            ['stored' => 'first', 'label' => 'first', 'quantity' => 0],
            ['stored' => 'second', 'label' => 'second', 'quantity' => 1],
        ], $this->db->select('SELECT stored,label,quantity FROM entries ORDER BY rowid'));
    }

    public function testDefaultMapOnAnInferredWriteParamAndReadSideNullRules(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\FieldDirections" interface="Test\Integration\WriteInput\FieldDirections"
                    secretConverter="Test\Integration\WriteInput\Secret">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" secret="true"/>
              </propertyMap>
              <writeMap id="Storage" type="Test\Integration\WriteInput\Payload"/>
              <resultMap id="Row" type="Test\Integration\WriteInput\Payload">
                <result column="stored" property="token" secret="true"/>
              </resultMap>
              <insert id="save" writeMap="Storage">INSERT INTO entries (stored) VALUES (#{token})</insert>
              <select id="rows" resultMap="Row">SELECT stored FROM entries ORDER BY rowid</select>
            </mapper>
            XML));
        $this->db->insert('INSERT INTO entries (stored) VALUES (NULL)');
        $mapper->save(new Payload(null, '', 1, false));
        self::assertSame([null, 'read:stored:null'], array_column($mapper->rows(), 'token'));
        self::assertSame([null], Secret::$calls);
        self::assertSame(['stored:null'], Secret::$reads);
        self::assertSame(['token' => 'stored:null'], $this->queries[1][1]);
    }

    /** @return array{KeyedEntries, UnitOfWork} */
    private function keyedEntries(): array
    {
        EntryIdConverter::$writes = [];
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\KeyedInput" interface="Test\Integration\WriteInput\KeyedEntries">
              <resultMap id="Row" type="Test\Integration\WriteInput\KeyedEntry" constructor="auto" insert="save" update="change">
                <id column="stored" property="id" converter="Test\Integration\WriteInput\EntryIdConverter"/>
                <result column="label" property="label"/>
              </resultMap>
              <propertyMap id="Fields" type="Test\Integration\WriteInput\KeyedEntry">
                <property name="id" access="method" method="idForWrite" converter="Test\Integration\WriteInput\EntryIdConverter"/>
              </propertyMap>
              <writeMap id="Storage" type="Test\Integration\WriteInput\KeyedEntry">
                <field property="id" column="stored"/>
                <field property="label" column="label"/>
              </writeMap>
              <select id="find" resultMap="Row">SELECT stored, label FROM entries WHERE stored = #{id}</select>
              <insert id="save" writeMap="Storage" writeParam="entry">
                INSERT INTO entries (stored, label, raw) VALUES (#{entry.stored}, #{entry.label}, #{entry.id})
              </insert>
              <update id="change">
                UPDATE entries SET label = #{entry.label} WHERE stored = #{entry.id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $context = new SessionContext();
        $mapper = $mapping->symbols->registry::create($this->clients, $context);
        $registry = new MapperRegistry([KeyedEntry::class => $mapper], $context);
        return [$mapper, new UnitOfWork($registry, $this->db->getTransactionManager())];
    }

    public function testManagedInsertChecksTheInputSharedByConvertedIdAliases(): void
    {
        [, $work] = $this->keyedEntries();
        $entry = new KeyedEntry(new EntryId('a-1'), 'new');
        $work->add($entry);
        $work->flush();
        $work->flush();

        self::assertSame(1, $entry->reads);
        self::assertSame([$entry->id], EntryIdConverter::$writes);
        self::assertSame([
            ['entry__stored' => 'A-1', 'entry__label' => 'new', 'entry__id' => 'A-1'],
        ], array_column($this->queries, 1));
        self::assertSame([['stored' => 'A-1', 'label' => 'new', 'raw' => 'A-1']], $this->db->select('SELECT stored, label, raw FROM entries'));
    }

    public function testManagedUpdateChecksTheHydratedIdBeforeConversion(): void
    {
        [$mapper, $work] = $this->keyedEntries();
        $this->db->insert("INSERT INTO entries (stored, label) VALUES ('A-2', 'old')");
        $entry = $mapper->find('A-2');
        $entry->label = 'edited';
        $this->queries = [];
        $work->flush();
        $work->flush();

        self::assertSame(1, $entry->reads);
        self::assertSame([$entry->id], EntryIdConverter::$writes);
        self::assertSame([['entry__label' => 'edited', 'entry__id' => 'A-2']], array_column($this->queries, 1));
        self::assertSame([['stored' => 'A-2', 'label' => 'edited']], $this->db->select('SELECT stored, label FROM entries'));
    }

    public function testStringableIdConversionMustPreserveTheStoredKey(): void
    {
        [$mapper] = $this->keyedEntries();
        $this->db->insert("INSERT INTO entries (stored, label) VALUES ('a-2', 'first'), ('A-2', 'second')");
        self::assertSame('second', $mapper->find('A-2')->label);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Conversion changes identity for id');
        $mapper->find('a-2');
    }

    public static function objectIdentities(): iterable
    {
        yield 'factory' => ['Factory', '', '', 'from', 'lower', 'Conversion changes identity for id'];
        yield 'constructor' => ['Constructor', 'constructor="auto"', '', 'from', 'CTOR', 'Assignment changes identity for id'];
        yield 'setter' => ['Setter', '', 'writeAccess="setter"', 'from', 'SET', 'Assignment changes identity for id'];
        yield 'opaque' => ['Opaque', '', '', 'opaque', 'VALUE', 'Expected an integer or string identity component'];
    }

    /** @dataProvider objectIdentities */
    public function testObjectIdentityIsCheckedBeforeRegistration(
        string $prefix, string $constructor, string $access, string $factory, string $key, string $message,
    ): void {
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\Generated\ObjectIds" classPrefix="{$prefix}" interface="Test\Integration\WriteInput\CastEntries">
              <resultMap id="Row" type="Test\Integration\WriteInput\CastEntry" {$constructor}>
                <id column="stored" property="id" cast="class:Test\Integration\WriteInput\EntryId::{$factory}" {$access}/>
              </resultMap>
              <select id="find" resultMap="Row">SELECT stored FROM entries WHERE stored = #{id}</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $context = new SessionContext();
        $mapper = $mapping->symbols->registry::create($this->clients, $context);
        $this->db->insert("INSERT INTO entries (stored) VALUES ('OK'), (:id)", ['id' => $key]);
        if ($factory === 'from') {
            $row = $mapper->find('OK');
            self::assertSame('OK', (string)$row->id);
            self::assertSame($row, $mapper->find('OK'));
        }
        try {
            $mapper->find($key);
            self::fail('A converted or assigned ID was accepted without preserving the row key.');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
        self::assertNull($context->identityMap->get(CastEntry::class, $key));
        self::assertNull($context->snapshotMap->get(CastEntry::class, $key));
    }

    public function testConvertedIdSubstitutionAtBindingCannotRedirectManagedUpdate(): void
    {
        [$mapper, $work] = $this->keyedEntries();
        $this->db->insert("INSERT INTO entries (stored, label) VALUES ('A-2', 'old'), ('A-3', 'other')");
        $entry = $mapper->find('A-2');
        $entry->label = 'edited';
        $entry->override = new EntryId('A-3');
        $this->queries = [];
        try {
            $work->flush();
            self::fail('A different ID at binding must stop the write.');
        } catch (\RuntimeException $error) {
            self::assertSame('Managed key changed before executing change.', $error->getMessage());
        }
        self::assertSame(1, $entry->reads);
        self::assertSame([], $this->queries);
        self::assertSame(['old', 'other'], array_column($this->db->select('SELECT label FROM entries ORDER BY stored'), 'label'));
    }

    public function testManagedKeyCastCanFirstRunInAConditionUsingThePropertyAlias(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\CastKey" interface="Test\Integration\WriteInput\Entries">
              <resultMap id="Row" type="Test\Integration\WriteInput\Entry" update="change">
                <id column="quantity" property="id" cast="int"/>
                <result column="label" property="token"/>
              </resultMap>
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Entry">
                <property name="id" cast="string"/>
              </propertyMap>
              <writeMap id="Storage" type="Test\Integration\WriteInput\Entry">
                <field property="id" column="quantity"/>
                <field property="token" column="label"/>
              </writeMap>
              <select id="find" resultMap="Row">SELECT quantity, label FROM entries WHERE quantity = CAST(#{id} AS TEXT)</select>
              <update id="change" writeMap="Storage" writeParam="entry">
                UPDATE entries SET label = #{entry.token}
                <where><if test="entry.id != null">quantity = #{entry.quantity}</if></where>
              </update>
            </mapper>
            XML));
        $this->db->insert("INSERT INTO entries (quantity, label) VALUES ('7', 'old')");
        $entry = $mapper->find(7);
        self::assertSame(7, $entry->id);
        $entry->token = 'edited';
        $this->queries = [];
        $mapper->updateGraph($entry);
        self::assertSame([['entry__token' => 'edited', 'entry__quantity' => '7']], array_column($this->queries, 1));
        self::assertSame([['label' => 'edited']], $this->db->select('SELECT label FROM entries'));
    }

    public function testManagedWritesKeepDomainSnapshotsAndRestoreStateAfterRollback(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\ManagedInput" interface="Test\Integration\WriteInput\Entries">
              <resultMap id="Row" type="Test\Integration\WriteInput\Entry" update="change" cacheUsage="read_write">
                <id column="quantity" property="id"/>
                <result column="stored" property="token" converter="Test\Integration\WriteInput\StoredToken"/>
              </resultMap>
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Entry">
                <property name="token" converter="Test\Integration\WriteInput\StoredToken"/>
              </propertyMap>
              <writeMap id="Storage" type="Test\Integration\WriteInput\Entry" propertyMap="Fields">
                <field property="id" column="quantity"/>
                <field property="token" column="stored"/>
              </writeMap>
              <select id="find" resultMap="Row" lookup="primaryKey">
                SELECT quantity, stored FROM entries WHERE quantity = #{id}
              </select>
              <update id="change" writeMap="Storage" writeParam="entry">
                UPDATE entries SET stored = #{entry.stored}, label = #{entry.token} WHERE quantity = #{entry.id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $this->db->insert("INSERT INTO entries (quantity,stored) VALUES (1,'db:before')");
        $context = new SessionContext();
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $mapper = $mapping->symbols->registry::create($this->clients, $context, $cache);
        $tx = $this->db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([Entry::class => $mapper], $context), $tx);
        StoredToken::$writes = [];
        $entry = $mapper->find(1);
        self::assertSame('before', $entry->token);
        self::assertSame($entry, $mapper->find(1));
        self::assertCount(2, $this->queries); // Seed insert and one primary-key lookup.
        $entry->token = 'after';
        $this->queries = [];
        $tx->beginTransaction();
        try {
            $work->flush();
            self::assertSame(['after'], StoredToken::$writes);
            self::assertCount(1, $this->queries);
            self::assertSame(['id' => 1, 'token' => 'after'], $context->snapshotMap->get(Entry::class, '1'));
            self::assertSame([['stored' => 'db:after', 'label' => 'db:after']], $this->db->select('SELECT stored, label FROM entries'));
        } finally {
            $tx->rollBack();
        }
        self::assertSame([['stored' => 'db:before', 'label' => null]], $this->db->select('SELECT stored, label FROM entries'));
        self::assertSame(['id' => 1, 'token' => 'before'], $context->snapshotMap->get(Entry::class, '1'));
        self::assertSame($entry, $context->identityMap->get(Entry::class, '1'));
        $this->queries = [];
        $work->flush();
        // The committed write refreshes the cached row once, using its database representation.
        self::assertSame([
            ['UPDATE entries SET stored = :entry__stored, label = :entry__token WHERE quantity = :entry__id',
                ['entry__stored' => 'db:after', 'entry__token' => 'db:after', 'entry__id' => 1]],
            ['SELECT quantity, stored FROM entries WHERE quantity = :id', ['id' => 1]],
        ], $this->queries);
        $this->queries = [];
        $work->flush();
        self::assertSame(['after', 'after'], StoredToken::$writes);
        self::assertSame(['id' => 1, 'token' => 'after'], $context->snapshotMap->get(Entry::class, '1'));
        $reader = $mapping->symbols->registry::create($this->clients, new SessionContext(), $cache);
        self::assertSame('after', $reader->find(1)->token);
        self::assertSame([], $this->queries);
    }

    public function testDynamicMappedCastRejectsNullBeforeSql(): void
    {
        $path = ProjectRoot::path('tests/fixtures/xml/examples/write-argument.xml');
        $mapper = $this->load((new MappingCompiler())->compileFile($path));
        $this->db->update('CREATE TABLE stock (quantity)');
        $this->queries = [];
        try {
            $mapper->store((object)['units' => null]);
            self::fail('Strict conversion was skipped');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Strict int cast', $error->getMessage());
        }
        self::assertSame([], $this->queries);
        $mapper->store((object)['units' => '0']);
        self::assertSame(['row__quantity' => 0], $this->queries[0][1]);
        self::assertSame([['quantity' => 0]], $this->db->select('SELECT quantity FROM stock'));
    }

    public function testOuterItemValueLivesThroughNestedIterationsOnly(): void
    {
        $mapper = $this->load((new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\NestedInput">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" converter="Test\Integration\WriteInput\NullableLabel"/>
              </propertyMap>
              <insert id="save">
                INSERT INTO entries (stored, label, raw) VALUES
                <foreach collection="rows" item="row" separator=",">
                  <foreach collection="details" item="detail" separator=",">
                    (#{row.token}, #{detail.token}, <if test="detail.token != null">#{detail.token}</if>)
                  </foreach>
                </foreach>
              </insert>
            </mapper>
            XML));
        $item = static fn($value) => new Payload($value, '', 1, false);
        $mapper->save([$item(0), $item(1)], [$item('a'), $item('b')]);
        self::assertSame([0, 'a', 'b', 1, 'a', 'b'], NullableLabel::$calls);
        $rows = $this->db->select('SELECT * FROM entries ORDER BY rowid');
        self::assertSame(['converted:1', 'converted:1', 'converted:4', 'converted:4'], array_column($rows, 'stored'));
        self::assertSame(['converted:2', 'converted:3', 'converted:5', 'converted:6'], array_column($rows, 'label'));
        self::assertSame(array_column($rows, 'label'), array_column($rows, 'raw'));
    }

    public function testHybridNullableRootAndNullFieldWithTheSameDefaultMap(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\HybridInput">
              <propertyMap id="Fields" type="Test\Integration\WriteInput\Payload">
                <property name="token" converter="Test\Integration\WriteInput\Label"/>
              </propertyMap>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml, HybridWrites::class);
        $compiler->validateDraft($draft);
        (new AttributeParser())->collectInto($draft, HybridWrites::class);
        $mapping = $compiler->compileDraft($draft);
        $direct = $compiler->compileXml($xml, HybridWrites::class, hybrid: new Mapper('Test\Generated\HybridInput'));
        self::assertEquals($direct->dml('save')->bindings, $mapping->dml('save')->bindings);
        $mapper = $this->load($mapping);
        $mapper->save(null);
        $mapper->save(new Payload(null, '', 0, false));
        self::assertSame([null], Label::$calls);
        self::assertSame([['item__token' => null], ['item__token' => 'label:null']], array_column($this->queries, 1));
    }
}
