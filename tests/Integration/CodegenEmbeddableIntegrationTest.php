<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Output\GenerationPublisher;
use Archetype\Codegen\Planning\EmbeddedNullPolicy;
use Archetype\Codegen\Planning\PropertyReadKind;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\GeneratedClassSource;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenEmbeddableIntegrationTest extends TestCase
{
    public function testNullIfAnyChecksTheEntireRowBeforeConvertingValues(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\OptionalPrice">
              <embeddableMap id="Money" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Money"
                             nullIfAny="true" constructor="auto">
                <result property="amount" column="amount" cast="strict:int" required="true"/>
                <result property="currency" column="currency"/>
              </embeddableMap>
              <resultMap id="Product" type="Archetype\Codegen\Embeddable\ExampleEmbeddable\Product">
                <id property="id" column="id"/>
                <embeddable property="price" map="Money" columnPrefix="price_"/>
              </resultMap>
            </mapper>
            XML);
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, ProjectRoot::path('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new OptionalPrice\OptionalPriceObjectConstructor();
        $row = ['id' => 1, 'price_amount' => 'unknown', 'price_currency' => null];
        self::assertNull(MapperHelper::readKey($builder->buildForProduct($row), 'price'));
        $row['price_currency'] = 'EUR';
        $row['price_amount'] = '15';
        $money = MapperHelper::readKey($builder->buildForProduct($row), 'price');
        self::assertSame(15, MapperHelper::readKey($money, 'amount'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing column: price_currency');
        $builder->buildForProduct(['id' => 1, 'price_amount' => null]);
    }

    public function testEmbeddableMapGeneratesBuilderAndSnapshot(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-embeddable.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $objectConstructorPath = 'Archetype/Codegen/Embeddable/ExampleEmbeddable/ExampleEmbeddableObjectConstructor.php';
        $this->assertArrayHasKey($objectConstructorPath, $files);
        $constructor = new GeneratedClassSource($files[$objectConstructorPath], $mapping->symbols->objectConstructor);
        $hydrator = $constructor->privateMethod('hydratorProduct');
        self::assertStringContainsString('$buildEmbeddableForMoney = self::buildEmbeddableForMoney(...);', $hydrator);
        self::assertStringContainsString("\$buildEmbeddableForMoney(\$row, \$prefix . 'price_')", $hydrator);
        $money = $constructor->privateMethod('buildEmbeddableForMoney');
        self::assertStringContainsString('if ($val_amount === null && $val_currency === null)', $money);
        self::assertStringContainsString('Missing required field: amount', $money);

        $mapperPath = 'Archetype/Codegen/Embeddable/ExampleEmbeddable/ExampleEmbeddableMapper.php';
        $this->assertArrayHasKey($mapperPath, $files);
        $mapper = new GeneratedClassSource($files[$mapperPath], $mapping->symbols->mapper);

        $block = $mapper->publicMethod('snapshotProduct');
        $this->assertStringContainsString("'price_amount' =>", $block);
        $this->assertStringContainsString("'price_currency' =>", $block);
    }

    public function testConstructorAndBoundHydratorReadEachPrefixIndependently(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Integration\EmbeddedRoute">
  <embeddableMap id="Point" type="Test\Integration\RoutePoint" nullIfAll="true">
    <result property="x" column="position"/>
  </embeddableMap>
  <resultMap id="Route" type="Test\Integration\Route" constructor="auto">
    <id property="id" column="id"/>
    <embeddable property="start" map="Point" columnPrefix="from_"/>
    <embeddable property="end" map="Point" columnPrefix="to_"/>
  </resultMap>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        $generated = (new StubGenerator())->generate($mapping);
        foreach (GenerationPublisher::publish($generated, ProjectRoot::path('var/generated'))->paths as $file) {
            if (str_ends_with($file, 'ObjectConstructor.php')) {
                require_once $file;
            }
        }
        $builder = new EmbeddedRoute\EmbeddedRouteObjectConstructor();
        $route = $builder->buildForRoute(['r_id' => 1, 'r_from_position' => 4, 'r_to_position' => null], 'r_');
        self::assertSame(4, MapperHelper::readKey($route->start, 'x'));
        self::assertNull($route->end);
        $builder->hydrateForRoute($route, ['id' => 2, 'from_position' => null, 'to_position' => 9]);
        self::assertSame(2, $route->id);
        self::assertNull($route->start);
        self::assertSame(9, MapperHelper::readKey($route->end, 'x'));
    }

    private const string PRICE_CATALOG = <<<'XML'
        <mapper namespace="Test\Integration\Pricing" interface="Test\Integration\PriceCatalog">
          <embeddableMap id="Money" type="Test\Integration\ItemPrice" constructor="auto" nullIfAll="true" readAccess="getter">
            <result property="amount" column="amount"/>
          </embeddableMap>
          <resultMap id="Item" type="Test\Integration\PricedItem" readAccess="getter" update="reprice"
                     cacheUsage="read_write" cacheRegion="priced.items">
            <id property="id" column="id" readAccess="reflection"/>
            <result property="name" column="name" readAccess="reflection"/>
            <embeddable property="price" map="Money" columnPrefix="shown_"/>
          </resultMap>
          <resultMap id="Band" type="Test\Integration\PriceBand">
            <id property="id" column="price_amount"/>
            <collection property="items" select="items" column="{amount=price_amount}" keyComparison="exactInteger" cacheUsage="read_only" cacheRegion="priced"/>
          </resultMap>
          <writeMap id="Changes" type="Test\Integration\PricedItem">
            <field property="id" column="id" write="insert"/>
            <field property="name" column="name"/>
            <embeddable property="price" map="Money" columnPrefix="price_"/>
          </writeMap>
          <select id="full" resultMap="Item">SELECT id, name, price_amount AS shown_amount FROM products WHERE id = #{id}</select>
          <select id="bands" resultMap="Band">SELECT price_amount FROM bands ORDER BY price_amount</select>
          <update id="reprice" writeMap="Changes">
            UPDATE products <set>
              <if test="fields.name">name = #{name},</if>
              <if test="fields.price_amount">price_amount = #{price_amount},</if>
            </set> WHERE id = #{id}
          </update>
        XML;

    public function testAttributedCollectionUsesTheSameEmbeddedPathsAsXml(): void
    {
        $compiler = new MappingCompiler();
        $xml = $compiler->compileXml(self::PRICE_CATALOG . <<<'XML'
          <select id="items" resultMap="Item">SELECT id, name, price_amount AS shown_amount FROM products WHERE price_amount = #{amount}</select>
        </mapper>
        XML);
        $hybrid = $compiler->compileXml(
            self::PRICE_CATALOG . '</mapper>', PriceCatalog::class, hybrid: new Mapper('Test\Integration\Pricing'),
        );

        $item = $xml->objects->results['Item'];
        $money = $xml->objects->embedded['Money'];
        $path = $item->paths['price.amount'];
        self::assertSame(['id', 'name', 'shown_amount'], $item->columns);
        self::assertSame('shown_', $item->embedded['price']->prefix);
        self::assertSame($money->map, $item->embedded['price']->target);
        self::assertSame(EmbeddedNullPolicy::All, $money->nullPolicy);
        self::assertSame($xml->mapper->getResultMap('Item'), $path->source);
        self::assertSame($xml->mapper->getEmbeddableMap('Money')->findField('amount'), $path->field);
        self::assertSame('price', $path->property);
        self::assertSame($money->paths['amount'], $path->leaf);
        self::assertSame([PropertyReadKind::Getter, 'getPrice'], [$path->kind, $path->method]);
        self::assertSame([PropertyReadKind::Getter, 'getAmount'], [$path->leaf->kind, $path->leaf->method]);
        $binding = $xml->dml('reprice')->bindings->inputs['price_amount'];
        self::assertSame('price.amount', $binding->property());
        self::assertSame([$path->method, $path->leaf->method], [$binding->read->method, $binding->embedded->method]);
        $fields = $xml->writes->operations['Item']->fields;
        self::assertSame(['name' => 'name', 'price_amount' => 'price.amount'], $fields->properties);
        self::assertSame(['name' => true, 'price' => true], $fields->required);
        self::assertSame(['name' => true, 'price_amount' => true], $fields->masks['reprice']);

        self::assertEquals($xml->objects, $hybrid->objects);
        self::assertEquals($xml->writes, $hybrid->writes);
        self::assertEquals($xml->cache, $hybrid->cache);
        self::assertEquals($xml->dml('reprice')->bindings, $hybrid->dml('reprice')->bindings);
        self::assertEquals($xml->dml('reprice')->direct, $hybrid->dml('reprice')->direct);
        self::assertEquals($xml->select('items')->sql, $hybrid->select('items')->sql);
        $generator = new StubGenerator();
        self::assertSame($generator->generate($xml)->all(), $generator->generate($hybrid)->all());
    }

    /** @requires extension pdo_sqlite */
    public function testGraphReusesTheEmbeddedSnapshotForTheCollectionKey(): void
    {
        $compiler = new MappingCompiler();
        $short = $compiler->compileXml(<<<'XML'
            <mapper namespace="Test\Integration\Narrow" interface="Test\Integration\PriceReader">
              <resultMap id="Item" type="Test\Integration\PricedItem">
                <id property="id" column="id"/>
                <result property="name" column="name"/>
              </resultMap>
              <select id="short" resultMap="Item">SELECT id, name FROM products WHERE id = #{id}</select>
            </mapper>
            XML);
        $full = $compiler->compileXml(
            self::PRICE_CATALOG . '</mapper>', PriceCatalog::class, hybrid: new Mapper('Test\Integration\Pricing'),
        );
        $generator = new StubGenerator();
        GeneratedClasses::load($generator->generate($short));
        GeneratedClasses::load($generator->generate($full));

        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE products(id INTEGER PRIMARY KEY, name TEXT, price_amount INTEGER)');
        $db->update('CREATE TABLE bands(price_amount INTEGER PRIMARY KEY)');
        $db->insert("INSERT INTO products VALUES(1,'one',34),(2,'two',NULL),(3,'three',77),(4,'four',99)");
        $db->insert('INSERT INTO bands VALUES(34),(77),(99)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $reader = Pricing\PricingRegistry::create($clients, new SessionContext(), $cache);
        $ids = static fn(PriceBand $band): array => array_column($band->items, 'id');
        self::assertSame([[1], [3], [4]], array_map($ids, $reader->bands()));
        $contains = static fn(int $amount): bool =>
            $reader->containsCollection(PriceBand::class . '::items', ['amount' => $amount]);
        self::assertSame([true, true, true], array_map($contains, [34, 77, 99]));

        $session = new SessionContext();
        $writer = Pricing\PricingRegistry::create($clients, $session, $cache);
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$calls): void {
            $calls[] = [$kind, $sql, $args];
        });
        $item = Narrow\NarrowRegistry::create($clients, $session)->short(1);
        $item->name = 'local';
        $original = ['id' => 1, 'name' => 'one'];
        self::assertSame($original, $session->snapshotMap->get(PricedItem::class, '1'));
        self::assertSame(0, $item->reads);
        self::assertSame($item, $writer->full(1));
        $money = MapperHelper::readKey($item, 'price');
        self::assertSame([1, 1], [$item->reads, $money->reads]);
        self::assertSame($item, $writer->full(1));
        self::assertSame('local', $item->name);
        self::assertSame([1, 1], [$item->reads, $money->reads]);
        self::assertSame($original + ['price_amount' => 34], $session->snapshotMap->get(PricedItem::class, '1'));
        self::assertSame(['name' => 'local', 'price_amount' => 34], $writer->snapshotEntity($item));
        self::assertSame([2, 2], [$item->reads, $money->reads]);

        $empty = $writer->full(2);
        self::assertNull(MapperHelper::readKey($empty, 'price'));
        self::assertSame(1, $empty->reads);
        self::assertSame(['name' => 'two', 'price_amount' => null], $writer->snapshotEntity($empty));
        self::assertSame(2, $empty->reads);

        $price = new ItemPrice(77);
        MapperHelper::assignKey($item, 'price', $price);
        $item->reads = 0;
        $mask = ['price_amount' => true];
        self::assertSame($mask, $writer->updateGraph($item, $mask));
        // One read for the snapshot and key, one for the confirmed SQL binding.
        self::assertSame([2, 2], [$item->reads, $price->reads]);
        self::assertSame($original + ['price_amount' => 77], $session->snapshotMap->get(PricedItem::class, '1'));
        self::assertSame([false, false, true], array_map($contains, [34, 77, 99]));
        $select = 'SELECT id, name, price_amount AS shown_amount FROM products WHERE id = :id';
        self::assertSame([
            ['select', 'SELECT id, name FROM products WHERE id = :id', ['id' => 1]],
            ['select', $select, ['id' => 1]],
            ['select', $select, ['id' => 1]],
            ['select', $select, ['id' => 2]],
            ['update', 'UPDATE products SET price_amount = :price_amount WHERE id = :id', ['price_amount' => 77, 'id' => 1]],
        ], $calls);
        self::assertSame($original + ['price_amount' => 77], $db->select('SELECT * FROM products WHERE id = 1')[0]);
        $calls = [];
        $fresh = Pricing\PricingRegistry::create($clients, new SessionContext(), $cache);
        self::assertSame([[], [1, 3], [4]], array_map($ids, $fresh->bands()));
        self::assertSame([['amount' => 34], ['amount' => 77]], array_column(array_slice($calls, 1), 2));
    }
}

final class RoutePoint
{
    private int $x;
}

final class Route
{
    public function __construct(public int $id, public ?RoutePoint $start, public ?RoutePoint $end) {}
}

class HasPrice
{
    private ?ItemPrice $price = null;
    public int $reads = 0;

    public function getPrice(): ?ItemPrice
    {
        ++$this->reads;
        return $this->price;
    }
}

final class PricedItem extends HasPrice
{
    public int $id;
    public string $name;
}

final class ItemPrice
{
    public int $reads = 0;

    public function __construct(private int $amount) {}

    public function getAmount(): int
    {
        ++$this->reads;
        return $this->amount;
    }
}

final class PriceBand
{
    public int $id;
    public array $items;
}

interface PriceReader
{
    public function short(int $id): PricedItem;
}

interface PriceCatalog
{
    public function full(int $id): PricedItem;
    public function bands(): array;

    #[Select('SELECT id, name, price_amount AS shown_amount FROM products WHERE price_amount = #{amount}')]
    #[ResultMap('Item')]
    public function items(int $amount): array;

    public function reprice(PricedItem $product, array $fields): int;
}
