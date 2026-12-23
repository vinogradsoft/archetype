<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\LazyCollectionReset;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class Shelf
{
    public int $id;
    public ShelfHighlight $featured;
    public ShelfItems $items;
}

class ShelfItem
{
    private int $id;
    private string $title;

    public function __construct(string $title = '')
    {
        $this->title = $title;
    }

    public function label(): string
    {
        return $this->id . ': ' . $this->title;
    }
}

class ShelfHighlight extends ShelfItem {}

final class SpecialShelfItem extends ShelfItem {}

class ConflictingShelfItems extends \ArrayObject
{
    protected bool $__lazyStarted = false;
}

class RequiredShelfItems extends \ArrayObject
{
    public function __construct(int $required) {}
}

class FinalShelfMethod extends \ArrayObject
{
    final public function total(): int { return 0; }
}

class ReservedShelfMethod extends \ArrayObject
{
    public function __lazyInit(): void {}
}

class UnusableDefault extends \ArrayObject
{
    private const int DEFAULT_LIMIT = 42;

    public function range(int $limit = self::DEFAULT_LIMIT): array { return []; }
}

class ShelfItems
{
    public int $clears = 0;
    public ?\Closure $onAdd = null;
    private array $items = [];
    private bool $fail = true;

    public function add(ShelfItem $item): void
    {
        $this->items[] = $item;
        if ($this->onAdd !== null) {
            ($this->onAdd)();
            return;
        }
        if ($this->fail) {
            $this->fail = false;
            throw new \DomainException('Interrupted fill');
        }
    }

    public function clear(): void
    {
        ++$this->clears;
        $this->items = [];
    }

    public function at(int $index): ShelfItem
    {
        return $this->items[$index];
    }

    public function labels(): array
    {
        return array_map(static fn(ShelfItem $item) => $item->label(), $this->items);
    }
}

interface ShelfRepository
{
    public function shelf(int $id): Shelf;
    public function featured(int $shelfId): ShelfHighlight;
    public function items(int $shelfId): array;
}

/** @requires extension pdo_sqlite */
final class CodegenLazyReloadTest extends TestCase
{
    private const string XML = <<<'XML'
        <mapper namespace="Test\Integration" classPrefix="Shelf" interface="Test\Integration\ShelfRepository">
          <resultMap id="Featured" type="Test\Integration\ShelfHighlight">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
          </resultMap>
          <resultMap id="Item" type="Test\Integration\ShelfItem">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
            <discriminator column="title" default="base">
              <case value="new" resultMap="Special"/>
            </discriminator>
          </resultMap>
          <resultMap id="Special" type="Test\Integration\SpecialShelfItem">
            <id property="id" column="id"/>
            <result property="title" column="title"/>
          </resultMap>
          <resultMap id="Shelf" type="Test\Integration\Shelf">
            <id property="id" column="id"/>
            <association property="featured" select="featured" column="id" lazy="true"/>
            <collection property="items" select="items" column="id" lazy="true" collectionClass="Test\Integration\ShelfItems"/>
          </resultMap>
          <select id="shelf" resultMap="Shelf">SELECT #{id} AS id</select>
          <select id="featured" resultMap="Featured">
            SELECT id, title FROM items WHERE shelf_id = #{shelfId} ORDER BY id LIMIT 1
          </select>
          <select id="items" resultMap="Item">
            SELECT id, title FROM items WHERE shelf_id = #{shelfId} ORDER BY id
          </select>
        </mapper>
        XML;

    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    /** @return array{PdoClient, Shelf} */
    private function shelf(): array
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE items (id INTEGER PRIMARY KEY, shelf_id INTEGER, title TEXT)');
        $db->insert("INSERT INTO items VALUES (1, 7, 'saved')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return [$db, ShelfRegistry::create($clients, new SessionContext())->shelf(7)];
    }

    public function testSingleProxyReloadsAfterOuterRollbackButNotAfterCommit(): void
    {
        [$db, $shelf] = $this->shelf();
        $featured = $shelf->featured;
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $db->update("UPDATE items SET title = 'pending'");
        self::assertSame('1: pending', $featured->label());
        $tx->commit();
        $tx->rollBack();
        $tx->beginTransaction();
        self::assertSame('1: saved', $featured->label());
        $tx->commit();
        $db->update("UPDATE items SET title = 'later'");
        self::assertSame('1: saved', $featured->label());
    }

    public function testCustomCollectionResetsOnlyWhenRetryingOrReloading(): void
    {
        [$db, $shelf] = $this->shelf();
        $items = $shelf->items;
        $queries = 0;
        $db->setLogger(static function (string $kind) use (&$queries): void {
            if ($kind === 'select') {
                ++$queries;
            }
        });
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->insert("INSERT INTO items VALUES (2, 7, 'new')");
        try {
            $items->labels();
            self::fail('The first add should have failed.');
        } catch (\DomainException $error) {
            self::assertSame('Interrupted fill', $error->getMessage());
        }
        self::assertSame(0, $items->clears);
        self::assertSame(['1: saved', '2: new'], $items->labels());
        self::assertInstanceOf(SpecialShelfItem::class, $items->at(1));
        self::assertSame(1, $items->clears);
        self::assertSame(['1: saved', '2: new'], $items->labels());
        self::assertSame(2, $queries, 'One interrupted load and one successful retry');
        $tx->rollBack();
        self::assertSame(['1: saved'], $items->labels());
        self::assertSame(2, $items->clears);
        self::assertSame(['1: saved'], $items->labels());
        self::assertSame(3, $queries, 'Only the rollback triggers another SELECT');
    }

    public function testInterruptedTransactionCannotLeaveALoadedProxyWithRolledBackItems(): void
    {
        [$db, $shelf] = $this->shelf();
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $db->update("UPDATE items SET title = 'transient'");
        $shelf->items->onAdd = static function () use ($tx): void {
            $tx->rollBack();
            $tx->beginTransaction();
        };
        try {
            $shelf->items->labels();
            self::fail('The load must stop before returning a rolled-back row.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level changed', $error->getMessage());
        } finally {
            $tx->commit();
        }
        $shelf->items->onAdd = static function (): void {};
        self::assertSame(['1: saved'], $shelf->items->labels());
    }

    public function testLazyAssociationFillsTheProxyWithoutCallingTheConstructor(): void
    {
        $xml = str_replace(
            'id="Featured" type="Test\Integration\ShelfHighlight"',
            'id="Featured" type="Test\Integration\ShelfHighlight" constructor="auto" writeAccess="setter"',
            self::XML,
        );
        $xml = str_replace('<id property="id"', '<id writeAccess="reflection" property="id"', $xml);
        // Isolate the proxy's assignment from completion of a managed SELECT.
        $xml = str_replace('<select id="featured"', '<select id="featured" noIdentity="true"', $xml);
        $compiler = new MappingCompiler();
        $eager = str_replace('column="id" lazy="true"/>', 'column="id"/>', $xml);
        self::assertSame(['title'], $compiler->compileXml($eager)->objects->results['Featured']->constructor);

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('ShelfHighlight::setTitle()');
        $compiler->compileXml($xml);
    }

    public function testDiscriminatorCaseRequiresItsOwnHydrationSetter(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('SpecialShelfItem::setId()');
        (new MappingCompiler())->compileXml(str_replace(
            '<resultMap id="Special"', '<resultMap id="Special" writeAccess="setter"', self::XML,
        ));
    }

    public function testAnAssociationProxyCannotChangeClassBasedOnADiscriminator(): void
    {
        $xml = str_replace('resultMap="Featured"', 'resultMap="Item"', self::XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("lazy association 'featured' requires a target without a discriminator");
        (new MappingCompiler())->validateXml($xml);
    }

    public function testLazyStateCannotShadowAPropertyOfTheParent(): void
    {
        $xml = str_replace(ShelfItems::class, ConflictingShelfItems::class, self::XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('reserved property ' . ConflictingShelfItems::class . '::$__lazyStarted');
        (new MappingCompiler())->compileXml($xml);
    }

    public function testLazyCollectionWithoutAResetOperationFailsDuringCompilation(): void
    {
        $xml = str_replace(ShelfItems::class, \ArrayIterator::class, self::XML);
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('must extend ArrayObject or provide public clear()');
        (new MappingCompiler())->compileXml($xml);
    }

    public static function invalidProxies(): iterable
    {
        yield 'constructor' => [RequiredShelfItems::class, 'constructible without arguments'];
        yield 'class' => [SpecialShelfItem::class, 'extensible'];
        yield 'final method' => [FinalShelfMethod::class, 'Cannot intercept final'];
        yield 'reserved method' => [ReservedShelfMethod::class, 'reserved method'];
        yield 'private default' => [UnusableDefault::class, 'private default constant'];
    }

    /** @dataProvider invalidProxies */
    public function testOnlyACompleteBuildChecksTheProxyClass(string $type, string $message): void
    {
        $draft = (new MapperXmlParser())->parseDraft(str_replace(ShelfItems::class, $type, self::XML));
        self::assertTrue((new MappingCompiler())->validateDraft($draft)->isSealed());
        self::assertFalse($draft->mapper->isSealed());
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage($message);
        (new MappingCompiler())->compileDraft($draft);
    }

    public function testTheProxyAndTheLoaderShareOneSerializableRelationPlan(): void
    {
        $mapping = (new MappingCompiler())->compileXml(self::XML);
        $plan = $mapping->lazy['Shelf.items'];
        $access = $mapping->select('shelf')->relations->selects[1];
        self::assertSame($plan, $access->load);
        self::assertSame(['shelfId' => 'id'], $access->load->columns);
        self::assertSame(['shelfId' => 'int'], $access->load->argumentTypes);
        self::assertSame(LazyCollectionReset::Clear, $plan->reset);
        self::assertSame('Item', $plan->target->getId());
        self::assertSame(ShelfItems::class, $plan->baseClass);
        self::assertSame($this->shelf()[1]->items::class, $plan->proxyClass);
        $report = StatementExplanation::describe($mapping, 'shelf');
        self::assertSame($plan->proxyClass, $report['read']['relations'][1]['proxy']);
        self::assertSame('loadItems', $report['read']['relations'][1]['loader']);
        $generator = new StubGenerator();
        self::assertSame($generator->generate($mapping)->all(), $generator->generate(unserialize(serialize($mapping)))->all());
    }
}
