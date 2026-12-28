<?php
declare(strict_types=1);

namespace Test\Integration\ReadDepth;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class Owner
{
    public int $id;
    public array $links;
}

final class Link
{
    public int $id;
    public ?int $previous;
    public ?Owner $owner;
}

interface LinkQueries
{
    public function owner(int $id): ?Owner;
    public function owners(): array;
    public function links(int $id): array;
    public function linksByIds(array $ids): array;
}

class Part
{
    public int $id;
    public string $kind;
}

final class ChildPart extends Part
{
    public ?Owner $parent;
}

interface PartQueries
{
    public function page(int $id): ?Owner;
}

final class CodegenReadDepthTest extends TestCase
{
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;
    private array $calls = [];

    protected function setUp(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE nodes (id INTEGER PRIMARY KEY, parent_id INTEGER)');
        $db->insert('INSERT INTO nodes VALUES (1,NULL),(2,1),(3,2),(4,2),(5,5),(6,7),(7,6),(8,3),(9,99),(10,11),(11,12),(12,0)');
        $db->setLogger(function (string $kind, string $sql, ?array $params): void {
            if (count($this->calls) >= 12) {
                throw new \LogicException('Unexpected repeated hydration');
            }
            $this->calls[] = array_values($params ?? []);
        });
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
    }

    private function generate(string $xml, string $method, array $expectedDepths): string
    {
        $mapping = (new MappingCompiler())->compileXml($xml);
        $read = StatementExplanation::describe($mapping, $method)['read'];
        self::assertSame(2, $read['relations'][0]['maxDepth']);
        // Check the actual nested entry points before executing recursive queries (including cache hits).
        foreach ($expectedDepths as $id => $declarations) {
            self::assertSame($declarations, array_keys($mapping->select($id)->relations->depths), $id);
        }
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry;
    }

    private function treeRegistry(): string
    {
        return $this->generate(
            file_get_contents(ProjectRoot::path('tests/fixtures/xml/examples/ancestor-read.xml')),
            'item', ['item' => ['Node.parent'], 'leaves' => []],
        );
    }

    public function testDepthIsLocalToTheActivePathEvenWhenInstancesAreReused(): void
    {
        $registry = $this->treeRegistry();
        $mapper = $registry::create($this->clients, new SessionContext());
        $leaves = $mapper->leaves();
        self::assertSame([4, 3], array_column($leaves, 'id'));
        self::assertSame([[], [2], [1]], $this->calls);
        self::assertSame($leaves[0]->parent, $leaves[1]->parent);
        self::assertSame(1, $leaves[1]->parent->parent->id);
        self::assertNull($leaves[0]->parent->parent->parent);
        $this->calls = [];
        self::assertSame($leaves, $mapper->leaves());
        self::assertSame([[], [2], [1]], $this->calls);
        $this->calls = [];
        self::assertNull($mapper->item(9)->parent);
        self::assertSame([[9], [99]], $this->calls);
        // Zero is a valid lookup argument even though a row with integer identity 0 is invalid.
        $this->calls = [];
        self::assertNull($mapper->item(12)->parent);
        self::assertSame([[12], [0]], $this->calls);
        foreach ([[10, 11, 12], [5, 5, 5], [6, 7, 6], [8, 3, 2]] as $ids) {
            $this->calls = [];
            try {
                $mapper->item($ids[0]);
                self::fail('Exceeded configured traversal depth');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('Node.parent', $e->getMessage());
                self::assertStringContainsString('maxDepth', $e->getMessage());
            }
            self::assertSame(array_map(fn($id) => [$id], $ids), $this->calls);
            $this->calls = [];
            self::assertSame($leaves[1], $mapper->item(3));
            self::assertSame([[3], [2], [1]], $this->calls);
        }
    }

    public function testPublicOnlyRootStartsTheFirstHopWithoutAWrappingMethod(): void
    {
        $mapping = (new MappingCompiler())->compileFile(ProjectRoot::path('tests/fixtures/xml/examples/ancestor-read.xml'));
        $generated = (new StubGenerator())->generate($mapping);
        $code = $generated->all()[str_replace('\\', '/', $mapping->symbols->mapper) . '.php'];
        self::assertStringNotContainsString('hydrateLeavesResult', $code);
        self::assertStringContainsString('hydrateItemResult(iterable $data, int $__depth1 = 0)', $code);
        self::assertSame(1, substr_count($code, 'exceeds maxDepth=2'));
    }

    public function testReentrantPublicReadUsesItsOwnDepthEvenWhenTheOuterReadHasSpentItsLimit(): void
    {
        $registry = $this->treeRegistry();
        $mapper = $registry::create($this->clients, new SessionContext());
        $nested = null;
        $this->clients->get('default')->setLogger(function (string $kind, string $sql, array $params) use ($mapper, &$nested): void {
            $this->calls[] = $params['id'];
            if ($this->calls === [3, 2, 1]) {
                $nested = $mapper->item(4);
            }
        });
        $outer = $mapper->item(3);
        // QueryLogCallback deliberately skips nested notifications.
        self::assertSame([3, 2, 1], $this->calls);
        self::assertSame(4, $nested?->id);
        self::assertSame(1, $nested->parent->parent->id);
        self::assertSame($outer->parent, $nested->parent);
    }

    public function testJoinedCollectionAndDiscriminatorPropagateTheSelectedBound(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\Parts" interface="Test\Integration\ReadDepth\PartQueries">
              <resultMap id="Page" type="Test\Integration\ReadDepth\Owner">
                <id property="id" column="id"/>
                <collection property="links" resultMap="Part" columnPrefix="p_"/>
              </resultMap>
              <resultMap id="Part" type="Test\Integration\ReadDepth\Part">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <discriminator column="kind" default="base"><case value="child" resultMap="Child"/></discriminator>
              </resultMap>
              <resultMap id="Child" type="Test\Integration\ReadDepth\ChildPart">
                <id property="id" column="id"/>
                <result property="kind" column="kind"/>
                <association property="parent" column="next" select="page" maxDepth="2"/>
              </resultMap>
              <select id="page" resultMap="Page">
                SELECT id, id * 10 AS p_id, CASE WHEN parent_id IS NULL THEN 'root' ELSE 'child' END AS p_kind,
                       parent_id AS p_next FROM nodes WHERE id = #{id}
              </select>
            </mapper>
            XML);
        self::assertSame(['Child.parent' => 1], $mapping->select('page')->relations->depths);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = $mapping->symbols->registry::create($this->clients, new SessionContext());
        $first = $mapper->page(3);
        self::assertSame([[3], [2], [1]], $this->calls);
        self::assertSame('root', $first->links[0]->parent->links[0]->parent->links[0]->kind);
        self::assertSame($first->links[0]->parent, $mapper->page(4)->links[0]->parent);
        $this->calls = [];
        try {
            $mapper->page(5);
            self::fail('A joined discriminator lost its bound');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Child.parent', $error->getMessage());
        }
        self::assertSame([[5], [5], [5]], $this->calls);
    }

    public static function loaders(): iterable
    {
        yield 'direct' => ['Direct', '', false];
        yield 'independent limits' => ['TwoBounds', '', false, 'maxDepth="3"'];
        yield 'collection cache' => ['Cached', 'cacheUsage="read_only"', true];
        $batch = 'batch="true" batchPositionColumn="list_pos" selectBatchId="linksByIds" batchChunk="1"';
        yield 'batch' => ['Batch', $batch, false];
        yield 'cached batch' => ['CachedBatch', $batch . ' cacheUsage="read_only"', true];
    }

    /** @dataProvider loaders */
    public function testBoundFollowsActualHydrationAcrossMethodsAndCacheHits(
        string $name, string $attrs, bool $cached, string $ownerLimit = '',
    ): void {
        $limits = $ownerLimit === '' ? ['Owner.links'] : ['Owner.links', 'Link.owner'];
        $batch = str_contains($name, 'Batch');
        $registry = $this->generate(<<<XML
            <mapper namespace="Test\Generated\Links{$name}" interface="Test\Integration\ReadDepth\LinkQueries">
              <resultMap id="Owner" type="Test\Integration\ReadDepth\Owner">
                <id property="id" column="id"/>
                <collection property="links" column="next_id" select="links" maxDepth="2" {$attrs}/>
              </resultMap>
              <resultMap id="Link" type="Test\Integration\ReadDepth\Link" cacheUsage="read_only">
                <id property="id" column="next_id"/>
                <result property="previous" column="parent_id"/>
                <association property="owner" column="parent_id" select="owner" {$ownerLimit}/>
              </resultMap>
              <select id="owner" resultMap="Owner">
                SELECT id, CASE WHEN parent_id IS NOT NULL THEN id * 10 END AS next_id FROM nodes WHERE id=#{id}
              </select>
              <select id="owners" resultMap="Owner">
                SELECT id, id * 10 AS next_id FROM nodes WHERE id IN (3,4) ORDER BY id DESC
              </select>
              <select id="links" resultMap="Link">
                SELECT id * 10 AS next_id, parent_id FROM nodes WHERE id * 10 = #{id}
              </select>
              <select id="linksByIds" resultMap="Link">
                <foreach collection="ids" item="id" index="pos" separator=" UNION ALL " empty="error">
                  SELECT #{pos} AS list_pos, id * 10 AS next_id, parent_id FROM nodes WHERE id * 10 = #{id}
                </foreach>
              </select>
            </mapper>
            XML, 'owner', [
                'owner' => $limits, 'owners' => [],
                'links' => $batch ? [] : $limits, 'linksByIds' => $batch ? $limits : [],
            ]);
        $arg = static fn(int $id) => $batch ? [0, $id] : [$id];
        $cold = [[3], $arg(30), [2], $arg(20), [1]];
        foreach ([$cold, $cached ? [[3], [2], [1]] : $cold] as $expected) {
            $this->calls = [];
            $mapper = $registry::create($this->clients, new SessionContext(), $this->cache);
            $root = $mapper->owner(3);
            self::assertSame($expected, $this->calls);
            self::assertSame(30, $root->links[0]->id);
            $next = $root->links[0]->owner;
            self::assertSame(2, $next->id);
            self::assertSame(20, $next->links[0]->id);
            self::assertSame(1, $next->links[0]->owner->id);
            self::assertSame([], $next->links[0]->owner->links);
        }
        $this->calls = [];
        try {
            $mapper->owner(5);
            self::fail('Unbounded re-entry via ' . $name);
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Owner.links', $error->getMessage());
        }
        // Neither loader may publish an incomplete recursive read.
        self::assertSame([[5], $arg(50), [5], $arg(50), [5]], $this->calls);
        if ($batch) {
            $this->calls = [];
            $roots = $mapper->owners();
            self::assertSame([4, 3], array_column($roots, 'id'));
            self::assertSame($roots[0]->links[0]->owner, $roots[1]->links[0]->owner);
            self::assertSame($cached ? [[], $arg(40), [2], [1]] : [[], $arg(40), $arg(30), [2], $arg(20), [1]], $this->calls);
        }
    }
}
