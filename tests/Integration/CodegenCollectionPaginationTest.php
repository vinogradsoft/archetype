<?php
declare(strict_types=1);

namespace Test\Integration\CollectionPaging;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\CollectionPaging\BatchFilter;
use Test\Generated\CollectionPaging\ContainerFilter;
use Test\Generated\CollectionPaging\OwnerFilter;
use Test\Generated\CollectionPaging\OwnerPage;
use Test\Generated\CollectionPaging\OwnerRegistry;
use Test\Generated\CollectionPaging\SeparateCursor;
use Test\Generated\CollectionPaging\SeparateFilter;
use Test\Generated\CollectionPaging\SeparatePage;
use Test\Generated\CollectionPaging\SeparateRegistry;
use Test\Support\GeneratedClasses;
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
        yield 'offset through an association' => ['<pagination id="OwnerPage"/>', 'Container'];
    }

    /** @dataProvider joinedPages */
    public function testAutomaticPagingCannotSplitJoinedCollections(string $page, string $map): void
    {
        $maps = self::MAPS;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Select 'owners' cannot paginate a joined collection");
        (new MappingCompiler())->validateXml(<<<XML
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
        $mapping = $this->generate(<<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Joined">
  $maps
  <resultMap id="Container" type="Test\Integration\CollectionPaging\Container">
    <id property="id" column="id"/>
    <association property="owner" resultMap="Owner" columnPrefix="owner_"/>
  </resultMap>
  <criteria id="OwnerFilter" resultMap="Owner">
    <field name="region" column="region" ops="eq"/>
    <sort name="code" column="code"/>
  </criteria>
  <criteria id="ContainerFilter" resultMap="Container">
    <field name="id" column="id" ops="eq"/>
    <sort name="id" column="id"/>
  </criteria>
</mapper>
XML);
        self::assertSame([], $mapping->statements);
        self::assertSame(['OwnerFilter', 'ContainerFilter'], array_keys($mapping->criteria));
        foreach ($mapping->criteria as $plan) {
            self::assertFalse($plan->canPage);
            self::assertSame([], $plan->pageTypes);
        }
        $nested = (new ContainerFilter())->whereIdEq(2)->orderByIdDesc();
        self::assertFalse(method_exists($nested, 'limit'));
        self::assertFalse(method_exists($nested, 'offset'));
        self::assertSame(
            'SELECT * FROM joined_rows WHERE id = :__crit1 ORDER BY id DESC',
            $nested->apply('SELECT * FROM joined_rows')['sql']
        );
        $filter = (new OwnerFilter())->whereRegionEq(1)->orderByCodeAsc();
        self::assertFalse(method_exists($filter, 'limit'));
        self::assertFalse(method_exists($filter, 'offset'));
        self::assertSame(
            'SELECT * FROM joined_rows WHERE region = :__crit1 ORDER BY code ASC',
            $filter->apply('SELECT * FROM joined_rows')['sql']
        );
    }

    public function testSecondaryAssociationDoesNotPropagateTheJoinedCollectionToItsParent(): void
    {
        $maps = self::MAPS;
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Container" interface="Test\Integration\CollectionPaging\ContainerMethods">
  $maps
  <resultMap id="Container" type="Test\Integration\CollectionPaging\Container">
    <id property="id" column="id"/>
    <association property="owner" resultMap="Owner" column="id" select="byCode"/>
  </resultMap>
  <criteria id="OuterFilter" resultMap="Container"><sort name="id" column="id"/></criteria>
  <criteria id="InnerFilter" resultMap="Owner"><sort name="code" column="code"/></criteria>
  <select id="byCode" resultMap="Owner">SELECT * FROM joined_rows WHERE code = #{code}</select>
</mapper>
XML);
        self::assertTrue($mapping->criteria['OuterFilter']->canPage);
        self::assertFalse($mapping->criteria['InnerFilter']->canPage);
    }

    private function secondarySelects(bool $includeOwners = true): string
    {
        $maps = str_replace('columnPrefix="item_"', 'column="{code=code,region=region}" select="items"', self::MAPS);
        $cursor = str_replace('OwnerPage', 'SeparateCursor', self::PAGE);
        $owners = $includeOwners ? <<<'XML'
  <select id="offsetOwners" resultMap="Owner" criteria="SeparateFilter" pagination="SeparatePage">
    SELECT region, code FROM owners ORDER BY region, code
  </select>
  <select id="cursorOwners" resultMap="Owner" criteria="SeparateFilter" pagination="SeparateCursor">
    SELECT region, code FROM owners
  </select>
XML : '';
        return <<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Separate" interface="Test\Integration\CollectionPaging\SeparateMethods">
  $maps
  <criteria id="SeparateFilter" resultMap="Owner">
    <field name="region" column="region" ops="eq"/>
  </criteria>
  <pagination id="SeparatePage"/>
  $cursor
  <select id="items" resultMap="Item">
    SELECT * FROM items WHERE region = #{region} AND code = #{code} ORDER BY id
  </select>
  $owners
</mapper>
XML;
    }

    public function testOnlyTheFinalStatementsDetermineWhichPagesCriteriaAccept(): void
    {
        $compiler = new MappingCompiler();
        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $draft = $parser->parseDraft($this->secondarySelects(includeOwners: false));
        $checked = $compiler->validateDraft($draft);
        self::assertSame(['items'], array_keys($checked->getStatements()));
        $xml = $this->secondarySelects();
        $source = $parser->parseDraft($xml)->mapper;
        foreach (['offsetOwners', 'cursorOwners'] as $id) {
            $draft->mapper->addStatement($source->getStatement($id));
        }
        $composed = $compiler->compileDraft($draft);
        $direct = $compiler->compileXml($xml);
        self::assertSame(['SeparatePage'], $composed->criteria['SeparateFilter']->pageTypes);
        self::assertEquals($direct->criteria, $composed->criteria);
        $expected = $generator->generate($direct)->all();
        self::assertSame($expected, $generator->generate($composed)->all());
        self::assertSame($expected, $generator->generate($composed)->all());
    }

    public function testSecondarySelectWithAnExplicitMapCanPageFilteredOwners(): void
    {
        $mapping = $this->generate($this->secondarySelects());
        self::assertTrue($mapping->criteria['SeparateFilter']->canPage);
        self::assertSame(['SeparatePage'], $mapping->criteria['SeparateFilter']->pageTypes);
        self::assertTrue($mapping->select('offsetOwners')->pageWithCriteria);
        self::assertFalse($mapping->select('cursorOwners')->pageWithCriteria);
        $mapper = SeparateRegistry::create($this->clients(), new SessionContext());
        $filtered = (new SeparateFilter())->whereRegionEq(1)->offset(1)->limit(1);
        $owners = $mapper->offsetOwners($filtered, new SeparatePage());
        self::assertSame([2], array_column($owners, 'code'));
        self::assertSame([10, 11], array_column($owners[0]->items, 'id'));
        $owners = $mapper->cursorOwners((new SeparateFilter())->whereRegionEq(1), (new SeparateCursor())->limit(1));
        self::assertSame([2], array_column($owners, 'code'));
        self::assertSame([10, 11], array_column($owners[0]->items, 'id'));
    }

    private function compositeBatch(string $item = '(#{key.region}, #{key.code})'): string
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'resultMap="Item" column="{code=code,region=region}" select="items" selectBatchId="batch" batch="true" keyComparison="exactInteger" batchParam="keys"',
            self::MAPS
        );
        $page = self::PAGE;
        return <<<XML
<mapper namespace="Test\Generated\CollectionPaging" classPrefix="Owner" interface="Test\Integration\CollectionPaging\Methods">
  $maps
  $page
  <criteria id="BatchFilter" resultMap="Owner">
    <field name="code" column="code" ops="eq"/>
  </criteria>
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
        $mapping = $this->generate($this->compositeBatch());
        self::assertTrue($mapping->criteria['BatchFilter']->canPage);
        self::assertSame([], $mapping->criteria['BatchFilter']->pageTypes);
        $filter = (new BatchFilter())->limit(2)->offset(1);
        self::assertSame('SELECT * FROM owners LIMIT 2 OFFSET 1', $filter->apply('SELECT * FROM owners')['sql']);
        $mapper = OwnerRegistry::create($this->clients(), new SessionContext());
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
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation batch select 'batch' cannot bind '{$invalid}'");
        (new MappingCompiler())->validateXml($this->compositeBatch($item));
    }

    private function scalarBatch(string $item = '#{region}'): string
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="{regions=region}" select="byRegion" batch="true" keyComparison="exactInteger"',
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
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation batch select 'byRegion' cannot bind 'region.id'");
        (new MappingCompiler())->validateXml($this->scalarBatch('#{region.id}'));
    }

    public function testOneNamedBatchColumnStillProvidesScalarKeys(): void
    {
        $this->generate($this->scalarBatch());
        $rows = \Test\Generated\CollectionPaging\NamedRegistry::create($this->clients(), new SessionContext())->all();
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
    <collection property="items" column="{region=owner_region,code=owner_code}" select="items" batch="true" keyComparison="exactInteger" selectBatchId="batch"/>
  </resultMap>
  <select id="all" resultMap="Owner">
    SELECT region AS owner_region, code AS owner_code FROM owners ORDER BY region, code
  </select>
  <select id="items" resultMap="Item">
    SELECT id, region AS owner_region, code AS owner_code FROM items WHERE region = #{region} AND code = #{code} ORDER BY id
  </select>
  <select id="batch" resultMap="Item">
    SELECT id, region AS owner_region, code AS owner_code FROM items WHERE (region, code) IN
    <foreach collection="keys" item="key" open="(" close=")" separator=",">(#{key.region}, #{key.code})</foreach>
    ORDER BY id
  </select>
</mapper>
XML);
        $owners = \Test\Generated\EmbeddedPaging\EmbeddedRegistry::create($this->clients(), new SessionContext())->all();
        self::assertSame([[12], [10, 11], [13], []], array_map(
            static fn(Owner $owner): array => array_column($owner->items, 'id'),
            $owners,
        ));
        self::assertEquals(new OwnerKey(1, 2), $owners[2]->items[0]->key);
    }

    private function scopedMapping(string $column, bool $batch = false): string
    {
        $options = $batch ? ' batch="true" keyComparison="exactInteger" selectBatchId="byKeys" batchParam="keys"' : '';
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
        $mapper = \Test\Generated\CollectionPaging\ScopedRegistry::create($this->clients(), new SessionContext());
        self::assertSame([12], array_column($mapper->inRegion(1)[0]->items, 'id'));
        self::assertSame([13], array_column($mapper->inRegion(2)[0]->items, 'id'));
    }

    public function testMissingImplicitTenantArgumentFailsInTheParser(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation select 'items' must have exactly one parameter");
        (new MappingCompiler())->validateXml($this->scopedMapping('code'));
    }

    public function testBatchMethodMustAcceptOnlyTheKeyListIncludingImplicitParameters(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation batch select 'byKeys' must use only parameter 'keys'");
        (new MappingCompiler())->validateXml($this->scopedMapping('{code=code,region=region}', true));
    }

    public function testColumnCannotSupplyAnObjectToASecondarySelect(): void
    {
        $maps = str_replace(
            'resultMap="Item" columnPrefix="item_"',
            'column="{owner=code,region=region}" select="items"',
            self::MAPS
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation select 'items' parameter 'owner' must accept a scalar column");
        (new MappingCompiler())->validateXml(<<<XML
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
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Relation select 'byRegion' parameter 'regions' must accept a scalar column");
        (new MappingCompiler())->validateXml(<<<XML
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

    private function generate(string $xml): CompiledMapping
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping;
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

interface ContainerMethods
{
    public function byCode(int $code): ?Owner;
}

interface SeparateMethods
{
    public function offsetOwners(SeparateFilter $criteria, SeparatePage $page): array;
    public function cursorOwners(SeparateFilter $criteria, SeparateCursor $page): array;
    public function items(int $code, int $region): array;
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
