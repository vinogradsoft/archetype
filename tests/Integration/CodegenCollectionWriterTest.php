<?php
declare(strict_types=1);

namespace Test\Integration\CollectionCases;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Owner
{
    public int $id;
    public object $items;

    public function setItems(object &$items): void
    {
        $this->items = &$items;
    }
}

final class Item
{
    public int $id;
    public int $groupId;
}

interface Lookup
{
    public function owners(): array;
}

interface BatchLookup extends Lookup
{
    public function items(array $ids): array;
}

class Keyed extends \ArrayObject
{
    public array $keys = [];

    public function set(int &$key, Item $item): void
    {
        $this->keys[] = &$key;
        $this[$key + 10] = $item;
    }
}

class Appending extends Keyed
{
    public array $references = [];

    public function add(Item &$item): void
    {
        $this->references[] = &$item;
        $this[] = $item;
    }
}

final class Merging extends Appending
{
    public int $calls = 0;

    public function merge(array &$items): void
    {
        ++$this->calls;
        $this->exchangeArray(array_reverse($items));
        $items = [];
    }
}

final class MagicList extends \ArrayObject
{
    public function __call(string $name, array $arguments): void
    {
        if ($name !== 'merge') {
            throw new \LogicException($name);
        }
        $this->exchangeArray($arguments[0]);
    }
}

final class InvalidMerge extends Appending
{
    public function merge(array $items, bool $overwrite): void {}
}

final class CodegenCollectionWriterTest extends TestCase
{
    private function xml(string $class, string $prefix = 'Probe'): string
    {
        return <<<XML
<mapper namespace="Test\CollectionCases" classPrefix="{$prefix}" interface="Test\Integration\CollectionCases\Lookup">
  <resultMap id="Owner" type="Test\Integration\CollectionCases\Owner">
    <id property="id" column="id"/>
    <collection property="items" resultMap="Item" columnPrefix="i_" collectionClass="{$class}"/>
  </resultMap>
  <resultMap id="Item" type="Test\Integration\CollectionCases\Item">
    <id property="id" column="id"/>
  </resultMap>
  <select id="owners" resultMap="Owner">SELECT 1 AS id, 7 AS i_id UNION ALL SELECT 1, 9 UNION ALL SELECT 2, NULL</select>
</mapper>
XML;
    }

    public static function writers(): iterable
    {
        yield 'merge before add' => [Merging::class, [9, 7]];
        yield 'add before set' => [Appending::class, [7, 9]];
        yield 'set before offsets' => [Keyed::class, [10 => 7, 11 => 9]];
        yield 'offsets' => [\ArrayObject::class, [7, 9]];
        yield 'magic merge' => [MagicList::class, [7, 9]];
    }

    /**
     * @requires extension pdo_sqlite
     * @dataProvider writers
     */
    public function testJoinedRowsUseTheFirstSupportedWriterAndSkipEmptyCollections(string $class, array $expected): void
    {
        $mapping = (new MappingCompiler())->compileXml($this->xml($class, (new \ReflectionClass($class))->getShortName()));
        $output = (new StubGenerator())->generate($mapping);
        GeneratedClasses::load($output);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $registry = $mapping->symbols->registry;
        [$first, $empty] = $registry::create($clients, new SessionContext())->owners();
        self::assertInstanceOf($class, $first->items);
        self::assertSame($expected, array_map(static fn(Item $item): int => $item->id, $first->items->getArrayCopy()));
        self::assertInstanceOf($class, $empty->items);
        self::assertCount(0, $empty->items);
        if ($class === Merging::class) {
            self::assertSame(1, $first->items->calls);
            self::assertSame(0, $empty->items->calls);
        } elseif ($class === Appending::class) {
            self::assertSame([7, 9], array_column($first->items->references, 'id'));
        } elseif ($class === Keyed::class) {
            self::assertSame([0, 1], $first->items->keys);
        }
        self::assertStringNotContainsString('CollectionHelper::', implode('', $output->all()));
    }

    /** @requires extension pdo_sqlite */
    public function testMergeByReferenceCannotConsumeTheBatchOfAnotherOwner(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\CollectionCases" classPrefix="Batch" interface="Test\Integration\CollectionCases\BatchLookup">
  <resultMap id="Owner" type="Test\Integration\CollectionCases\Owner" assign="setter">
    <id property="id" column="id"/>
    <collection property="items" select="items" column="group_id" batch="true" batchPositionColumn="list_pos"
                collectionClass="Test\Integration\CollectionCases\Merging"/>
  </resultMap>
  <resultMap id="Item" type="Test\Integration\CollectionCases\Item">
    <id property="id" column="id"/>
    <result property="groupId" column="group_id"/>
  </resultMap>
  <select id="owners" resultMap="Owner">
    SELECT 1 AS id, 0 AS group_id UNION ALL SELECT 2, 0 UNION ALL SELECT 3, NULL
  </select>
  <select id="items" resultMap="Item">
    <foreach collection="ids" item="id" index="pos" separator=" UNION ALL " empty="error">
      SELECT #{pos} AS list_pos, 9 AS id, 0 AS group_id WHERE 0 = #{id}
    </foreach>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => new PdoClient(new SqliteAccess([])));
        $bindings = [];
        $clients->get('default')->setLogger(static function (string $kind, string $sql, ?array $args) use (&$bindings): void {
            $bindings[] = array_values($args ?? []);
        });
        $registry = $mapping->symbols->registry;
        [$first, $second, $empty] = $registry::create($clients, new SessionContext())->owners();
        self::assertSame([[], [0, 0]], $bindings);
        self::assertNotSame($first->items, $second->items);
        self::assertSame(9, $first->items[0]->id);
        self::assertSame($first->items[0], $second->items[0]);
        self::assertCount(0, $empty->items);
        self::assertSame(0, $empty->items->calls);
    }

    public static function invalidCollections(): iterable
    {
        yield 'unavailable' => ['MissingList', 'class not found'];
        yield 'constructor' => [\DatePeriod::class, 'constructible without arguments'];
        yield 'no writer' => [\stdClass::class, 'Unsupported collection class'];
        yield 'invalid preferred writer' => [InvalidMerge::class, '::merge()'];
    }

    /** @dataProvider invalidCollections */
    public function testFullBuildNamesTheInvalidCollectionBeforeAnyRead(string $class, string $reason): void
    {
        try {
            (new MappingCompiler())->compileXml($this->xml($class));
            self::fail('Expected a collection plan error.');
        } catch (MappingException $error) {
            self::assertStringContainsString($reason, $error->getMessage());
            self::assertStringContainsString($class, $error->getMessage());
            self::assertSame('Owner', $error->definitionId);
            self::assertSame('items', $error->definitionProperty);
            self::assertSame(4, $error->xmlLine);
        }
    }
}
