<?php
declare(strict_types=1);

namespace Test\Integration\CollectionPaging;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperParseException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Generated\CollectionPaging\OwnerFilter;
use Test\Generated\CollectionPaging\OwnerPage;
use Test\Generated\CollectionPaging\OwnerRegistry;
use Test\Support\SqliteAccess;

final class CodegenCollectionPaginationTest extends TestCase
{
    private const string MAPS = <<<'XML'
  <resultMap id="Owner" type="Test\Integration\CollectionPaging\Owner">
    <id property="region" column="region"/>
    <id property="code" column="code"/>
    <collection property="items" resultMap="Item" columnPrefix="item_"/>
  </resultMap>
  <resultMap id="Item" type="Test\Integration\CollectionPaging\Item">
    <id property="id" column="id"/>
    <result property="region" column="region"/>
    <result property="code" column="code"/>
  </resultMap>
XML;

    private const string PAGE = <<<'XML'
  <pagination id="OwnerPage" mode="keyset">
    <field name="region" column="region" dir="asc"/>
    <field name="code" column="code" dir="desc"/>
  </pagination>
XML;

    public static function joinedPages(): iterable
    {
        yield 'cursor' => [self::PAGE, 'Owner'];
        yield 'offset' => ['<pagination id="OwnerPage"/>', 'Owner'];
        yield 'collection inside an association' => [self::PAGE, 'Container'];
    }

    /** @dataProvider joinedPages */
    public function testAutomaticPagingCannotSplitJoinedCollections(string $page, string $map): void
    {
        $maps = self::MAPS;
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Select 'owners' cannot paginate a joined collection");
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Test\Generated\CollectionPaging" interface="Test\Integration\CollectionPaging\PageMethods">
  $maps
  <resultMap id="Container" type="Test\Integration\CollectionPaging\Container">
    <id property="id" column="id"/>
    <association property="owner" resultMap="Owner" columnPrefix="owner_"/>
  </resultMap>
  $page
  <select id="owners" resultMap="$map" pagination="OwnerPage">SELECT * FROM joined_rows</select>
</mapper>
XML);
    }

    public function testJoinedCriteriaExposeFiltersAndSortingWithoutRowLimits(): void
    {
        $maps = self::MAPS;
        $this->generate(<<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Joined">
  $maps
  <criteria id="OwnerFilter" resultMap="Owner">
    <field name="region" column="region" ops="eq"/>
    <sort name="code" column="code"/>
  </criteria>
</mapper>
XML);
        $filter = (new OwnerFilter())->whereRegionEq(1)->orderByCodeAsc();
        self::assertFalse(method_exists($filter, 'limit'));
        self::assertFalse(method_exists($filter, 'offset'));
        self::assertSame(
            'SELECT * FROM joined_rows WHERE region = :__crit1 ORDER BY code ASC',
            $filter->apply('SELECT * FROM joined_rows')['sql']
        );
    }

    private function compositeBatch(string $item = '(#{key.region}, #{key.code})'): string
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="{code=code,region=region}" select="items" selectBatchId="batch" batch="true" batchParam="keys"',
            self::MAPS
        );
        $page = self::PAGE;
        return <<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Owner" interface="Test\Integration\CollectionPaging\Methods">
  $maps
  $page
  <select id="owners" resultMap="Owner" pagination="OwnerPage">
    SELECT region, code FROM owners
  </select>
  <select id="items" resultMap="Item">
    SELECT * FROM items WHERE region = #{region} AND code = #{code} ORDER BY id
  </select>
  <select id="batch" resultMap="Item">
    SELECT * FROM items WHERE (region, code) IN
    <foreach collection="keys" item="key" open="(" close=")" separator=",">$item</foreach>
    ORDER BY id
  </select>
</mapper>
XML;
    }

    public function testBatchSelectPagesWholeCompositeOwnersWithMixedDirections(): void
    {
        $this->generate($this->compositeBatch());
        $mapper = OwnerRegistry::create($this->clients());
        $cursor = (new OwnerPage())->limit(1);
        $actual = [];
        foreach ([[1, 2], [1, 1], [2, 2], [2, 1]] as [$region, $code]) {
            $rows = $mapper->owners($cursor);
            self::assertCount(1, $rows);
            $owner = $rows[0];
            self::assertSame([$region, $code], [$owner->region, $owner->code]);
            $actual[] = array_column($owner->items, 'id');
            $cursor->after(['code' => $code, 'region' => $region]);
        }
        self::assertSame([], $mapper->owners($cursor));
        self::assertSame([[10, 11], [12], [], [13]], $actual);
    }

    public static function invalidCompositeBindings(): iterable
    {
        yield 'missing property' => ['(#{key.zone}, #{key.code})', 'key.zone'];
        yield 'whole array' => ['#{key}', 'key'];
        yield 'conditional' => ['<if test="key.code != null">(#{key.region}, #{key.typo})</if>', 'key.typo'];
    }

    /** @dataProvider invalidCompositeBindings */
    public function testCompositeBatchRequiresBindingsToNamedParts(string $item, string $invalid): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Relation batch select 'batch' cannot bind '{$invalid}'");
        (new MapperXmlParser())->parseString($this->compositeBatch($item));
    }

    private function scalarBatch(string $item = '#{region}'): string
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="{regions=region}" select="byRegion" batch="true"',
            self::MAPS
        );
        return <<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Named" interface="Test\Integration\CollectionPaging\NamedMethods">
  $maps
  <select id="all" resultMap="Owner">SELECT region, code FROM owners WHERE code = 1 ORDER BY region</select>
  <select id="byRegion" resultMap="Item">
    SELECT * FROM items WHERE region IN
    <foreach collection="regions" item="region" open="(" close=")" separator=",">$item</foreach>
    ORDER BY id
  </select>
</mapper>
XML;
    }

    public function testScalarBatchCannotReadPropertiesFromAnInteger(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Relation batch select 'byRegion' cannot bind 'region.id'");
        (new MapperXmlParser())->parseString($this->scalarBatch('#{region.id}'));
    }

    public function testOneNamedBatchColumnStillProvidesScalarKeys(): void
    {
        $this->generate($this->scalarBatch());
        $rows = \Test\Generated\CollectionPaging\NamedRegistry::create($this->clients())->all();
        self::assertSame([10, 11, 12], array_column($rows[0]->items, 'id'));
        self::assertSame([13], array_column($rows[1]->items, 'id'));
    }

    public function testBatchGroupingUsesPrefixedColumnsFromAnEmbeddedKey(): void
    {
        $this->generate(<<<'XML'
<mapper namespace="Test\Generated\EmbeddedPaging" classPrefix="Embedded" interface="Test\Integration\CollectionPaging\EmbeddedMethods">
  <embeddableMap id="Key" type="Test\Integration\CollectionPaging\OwnerKey" constructor="explicit">
    <constructor><arg property="code"/><arg property="region"/></constructor>
    <result property="code" column="code"/>
    <result property="region" column="region"/>
  </embeddableMap>
  <resultMap id="Item" type="Test\Integration\CollectionPaging\EmbeddedItem">
    <id property="id" column="id"/>
    <embeddable property="key" map="Key" columnPrefix="owner_"/>
  </resultMap>
  <resultMap id="Owner" type="Test\Integration\CollectionPaging\Owner">
    <id property="region" column="owner_region"/>
    <id property="code" column="owner_code"/>
    <collection property="items" column="{region=owner_region,code=owner_code}" select="items" batch="true" selectBatchId="batch"/>
  </resultMap>
  <select id="all" resultMap="Owner">
    SELECT region AS owner_region, code AS owner_code FROM owners ORDER BY region, code
  </select>
  <select id="items" resultMap="Item">
    SELECT id, region AS owner_region, code AS owner_code FROM items WHERE region = #{region} AND code = #{code}
  </select>
  <select id="batch" resultMap="Item">
    SELECT id, region AS owner_region, code AS owner_code FROM items WHERE (region, code) IN
    <foreach collection="keys" item="key" open="(" close=")" separator=",">(#{key.region}, #{key.code})</foreach>
    ORDER BY id
  </select>
</mapper>
XML);
        $owners = \Test\Generated\EmbeddedPaging\EmbeddedRegistry::create($this->clients())->all();
        self::assertSame([[12], [10, 11], [13], []], array_map(
            static fn(Owner $owner): array => array_column($owner->items, 'id'),
            $owners,
        ));
        self::assertEquals(new OwnerKey(1, 2), $owners[2]->items[0]->key);
    }

    private function scopedMapping(string $column, bool $batch = false): string
    {
        $options = $batch ? ' batch="true" selectBatchId="byKeys" batchParam="keys"' : '';
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="' . $column . '" select="items"' . $options,
            self::MAPS
        );
        return <<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Scoped" interface="Test\Integration\CollectionPaging\ScopedMethods"
        tenantColumn="region" tenantParam="region">
  $maps
  <select id="inRegion" resultMap="Owner">SELECT region, code FROM owners ORDER BY code</select>
  <select id="items" resultMap="Item">SELECT * FROM items WHERE code = #{code} ORDER BY id</select>
  <select id="byKeys" resultMap="Item">
    SELECT * FROM items WHERE code IN
    <foreach collection="keys" item="key" open="(" close=")" separator=",">#{key.code}</foreach>
  </select>
</mapper>
XML;
    }

    public function testCompositeRelationIncludesImplicitTenantArgumentInMethodOrder(): void
    {
        $this->generate($this->scopedMapping('{code=code,region=region}'));
        $mapper = \Test\Generated\CollectionPaging\ScopedRegistry::create($this->clients());
        self::assertSame([12], array_column($mapper->inRegion(1)[0]->items, 'id'));
        self::assertSame([13], array_column($mapper->inRegion(2)[0]->items, 'id'));
    }

    public function testMissingImplicitTenantArgumentFailsInTheParser(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Relation select 'items' must have exactly one parameter");
        (new MapperXmlParser())->parseString($this->scopedMapping('code'));
    }

    public function testBatchMethodMustAcceptOnlyTheKeyListIncludingImplicitParameters(): void
    {
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Relation batch select 'byKeys' must use only parameter 'keys'");
        (new MapperXmlParser())->parseString($this->scopedMapping('{code=code,region=region}', true));
    }

    public function testColumnCannotSupplyAnObjectToASecondarySelect(): void
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="{owner=code,region=region}" select="items"',
            self::MAPS
        );
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Relation select 'items' parameter 'owner' must accept a scalar column");
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Test\Generated\ScalarKey" interface="Test\Integration\CollectionPaging\ObjectKeyMethods">
  $maps
  <select id="all" resultMap="Owner">SELECT region, code FROM owners</select>
  <select id="items" resultMap="Item">
    SELECT * FROM items WHERE region = #{region} AND code = #{owner.code}
  </select>
</mapper>
XML);
    }

    public function testNonBatchRelationCannotPassOneColumnToAListParameter(): void
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="region" select="byRegion"',
            self::MAPS
        );
        $this->expectException(MapperParseException::class);
        $this->expectExceptionMessage("Relation select 'byRegion' parameter 'regions' must accept a scalar column");
        (new MapperXmlParser())->parseString(<<<XML
<mapper namespace="Test\Generated\ScalarKey" interface="Test\Integration\CollectionPaging\NamedMethods">
  $maps
  <select id="all" resultMap="Owner">SELECT region, code FROM owners</select>
  <select id="byRegion" resultMap="Item">
    SELECT * FROM items WHERE region IN
    <foreach collection="regions" item="region" open="(" close=")" separator=",">#{region}</foreach>
  </select>
</mapper>
XML);
    }

    private function clients(): ClientRegistry
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE owners (region INT, code INT, PRIMARY KEY (region, code))');
        $db->update('CREATE TABLE items (id INTEGER PRIMARY KEY, region INT, code INT)');
        $db->update('INSERT INTO owners VALUES (2,1), (1,1), (1,2), (2,2)');
        $db->update('INSERT INTO items VALUES (10,1,2), (11,1,2), (12,1,1), (13,2,1)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return $clients;
    }

    private function generate(string $xml): void
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
    }
}

interface ObjectKeyMethods
{
    public function all(): array;
    public function items(Owner $owner, int $region): array;
}

interface NamedMethods
{
    public function all(): array;
    public function byRegion(array $regions): array;
}

interface ScopedMethods
{
    public function inRegion(int $region): array;
    public function items(int $region, int $code): array;
    public function byKeys(array $keys, int $region): array;
}

interface PageMethods
{
    public function owners(OwnerPage $pagination): array;
}

interface Methods extends PageMethods, ItemMethods {}

interface EmbeddedMethods extends ItemMethods
{
    public function all(): array;
}

interface ItemMethods
{
    public function items(int $code, int $region): array;
    public function batch(array $keys): array;
}

final readonly class OwnerKey
{
    public function __construct(public int $code, public int $region) {}
}

final class EmbeddedItem
{
    public int $id;
    public OwnerKey $key;
}

final class Container
{
    public int $id;
    public Owner $owner;
}

final class Owner
{
    public int $region;
    public int $code;
    public array $items;
}

final class Item
{
    public int $id;
    public int $region;
    public int $code;
}
