<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\AttributeParser;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;
use Archetype\Mapping\Select;
use PHPUnit\Framework\TestCase;

#[Mapper(namespace: 'Test\Hierarchy')]
interface HierarchyQueries
{
    #[Select(sql: 'SELECT id FROM nodes WHERE id = #{id}')]
    #[ResultMap('Node')]
    public function node(int $id): ?HierarchyNode;
}

interface BatchProfiles
{
    public function roots(): array;
    public function one(int $id): array;
    public function many(array $ids): array;
}

interface HierarchyCommands extends HierarchyQueries
{
    public function other(int $id): ?\stdClass;
    public function detach(int $id): int;
}

interface SinglePassReads
{
    public function roots(): array;
    public function parentOf(int $id): array;
    public function hydrateParentOfResult(): array;
}

final class HierarchyNode
{
    public int $id;
    public ?self $parent;
    public ?\stdClass $other;
}

final class CodegenSecondaryReadTest extends TestCase
{
    public static function cycles(): iterable
    {
        $open = '<mapper namespace="App\Cycle">';
        $nodes = '<select id="node" resultMap="Node">SELECT * FROM nodes WHERE id = #{id}</select>';
        $byIds = <<<'XML'
            <select id="nodes" resultMap="Node">SELECT * FROM nodes WHERE id IN
              <foreach collection="ids" item="id" open="(" close=")" separator=",">#{id}</foreach>
            </select>
            XML;
        foreach ([
            'direct' => ['association', '', 'node', 'select'],
            'collection cache' => ['collection', 'cacheUsage="read_only"', 'node', 'select'],
            'batch' => ['collection', 'batch="true" keyComparison="exactInteger"', 'nodes', 'batch'],
            'separate batch' => ['association', 'batch="true" selectBatchId="nodes"', 'node', 'batch'],
            'batch cache' => ['collection', 'batch="true" keyComparison="exactInteger" selectBatchId="nodes" cacheUsage="read_only"', 'node', 'batch'],
        ] as $label => [$tag, $attrs, $id, $mode]) {
            $xml = <<<XML
                {$open}
                  <resultMap id="Node" type="App\Node">
                    <id property="id" column="id"/>
                    <{$tag} property="peers" select="{$id}" column="id" {$attrs}/>
                  </resultMap>
                  {$nodes}
                  {$byIds}
                </mapper>
                XML;
            yield $label => [$xml, 'Node', 'peers', 4, ['Node.peers', $mode === 'batch' ? 'batch nodes' : 'select node']];
        }

        yield 'two methods across clients' => [<<<XML
            {$open}
              <resultMap id="Node" type="App\Node">
                <id property="id" column="id"/>
                <association property="detail" select="detail" column="id"/>
              </resultMap>
              <resultMap id="Detail" type="App\Detail">
                <id property="id" column="id"/>
                <association property="owner" select="node" column="id"/>
              </resultMap>
              {$nodes}
              <select id="detail" client="other" resultMap="Detail">SELECT * FROM details WHERE id = #{id}</select>
            </mapper>
            XML, 'Detail', 'owner', 8, ['Node.detail', 'select detail', 'Detail.owner', 'select node']];

        yield 'a limit on another edge leaves the self-cycle unbounded' => [<<<XML
            {$open}
              <resultMap id="Node" type="App\Node">
                <id property="id" column="id"/>
                <association property="parent" select="node" column="id" maxDepth="2"/>
                <association property="other" select="node" column="id"/>
              </resultMap>
              {$nodes}
            </mapper>
            XML, 'Node', 'other', 5, ['Node.other', 'select node', 'Node']];

        yield 'joined path to a batch' => [<<<XML
            {$open}
              <resultMap id="Node" type="App\Node">
                <id property="id" column="id"/>
                <association property="detail" resultMap="Detail" columnPrefix="d_"/>
              </resultMap>
              <resultMap id="Detail" type="App\Detail">
                <id property="id" column="id"/>
                <collection property="owners" select="nodes" column="id" batch="true" keyComparison="exactInteger"/>
              </resultMap>
              {$byIds}
            </mapper>
            XML, 'Detail', 'owners', 8, ['Node.detail', 'JOIN', 'Detail.owners', 'batch nodes']];

        yield 'discriminator case' => [<<<XML
            {$open}
              <resultMap id="Node" type="App\Node">
                <id property="id" column="id"/><result property="kind" column="kind"/>
                <discriminator column="kind"><case value="folder" resultMap="Folder"/></discriminator>
              </resultMap>
              <resultMap id="Folder" type="App\Folder">
                <id property="id" column="id"/><result property="kind" column="kind"/>
                <collection property="contents" select="node" column="id"/>
              </resultMap>
              {$nodes}
            </mapper>
            XML, 'Folder', 'contents', 8, ['Folder.contents', 'select node', 'Node']];
    }

    /** @dataProvider cycles */
    public function testCycleReportsTheClosingDeclarationOnEveryCheck(
        string $xml, string $id, string $property, int $line, array $path,
    ): void {
        $draft = (new MapperXmlParser())->parseDraft($xml);
        $compiler = new MappingCompiler();
        foreach (['validateDraft', 'compileDraft'] as $check) {
            try {
                $compiler->$check($draft);
                self::fail('Unbounded secondary read');
            } catch (MappingException $error) {
                self::assertSame(['resultMap', $id, $property, $line], [
                    $error->definitionKind, $error->definitionId, $error->definitionProperty, $error->xmlLine,
                ]);
                foreach (['Cyclic', ...$path] as $part) {
                    self::assertStringContainsString($part, $error->description);
                }
            }
        }
    }

    public function testBoundedHydrationReservesItsPrivateMethodBeforeGeneration(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("relation row hydrator for statement 'node'");
        (new MappingCompiler())->validateXml(<<<'XML'
            <mapper namespace="App\Tree">
              <resultMap id="Node" type="App\Node">
                <id property="id" column="id"/>
                <association property="parent" select="node" column="parent_id" maxDepth="1"/>
              </resultMap>
              <select id="node" resultMap="Node">SELECT * FROM nodes WHERE id=#{id}</select>
              <select id="hydrateNodeResult" resultType="array">SELECT 1</select>
            </mapper>
            XML);
    }

    public function testSinglePassBoundNeedsNoCounterEvenWhenTwoRelationsUseTheSameTarget(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Versions" interface="Test\Unit\SinglePassReads">
              <resultMap id="Initial" type="App\Initial">
                <id property="id" column="id"/>
                <collection property="parents" select="parentOf" column="parent_id" maxDepth="1"/>
                <collection property="others" select="parentOf" column="other_id"/>
              </resultMap>
              <resultMap id="Middle" type="App\Middle">
                <id property="id" column="id"/>
                <association property="parent" resultMap="FinalNode" columnPrefix="p_"/>
              </resultMap>
              <resultMap id="FinalNode" type="App\FinalNode"><id property="id" column="id"/></resultMap>
              <select id="roots" resultMap="Initial">SELECT * FROM nodes</select>
              <select id="parentOf" resultMap="Middle">SELECT * FROM nodes WHERE id=#{id}</select>
              <select id="hydrateParentOfResult" resultType="array">SELECT 1</select>
            </mapper>
            XML);
        self::assertSame([], $mapping->select('roots')->relations->depths);
        self::assertSame([], $mapping->select('parentOf')->relations->depths);
    }

    public function testRecursiveReadsPreserveAllTargetsForExplicitWriteInvalidation(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="App\Tree" interface="Test\Unit\HierarchyCommands">
              <resultMap id="Node" type="Test\Unit\HierarchyNode">
                <id property="id" column="id"/>
                <association property="other" select="other" column="other_id" maxDepth="1"/>
                <association property="parent" select="node" column="parent_id" maxDepth="2"/>
              </resultMap>
              <resultMap id="Other" type="\stdClass"><id property="id" column="id"/></resultMap>
              <select id="other" resultMap="Other">SELECT * FROM others WHERE id = #{id}</select>
              <select id="node" resultMap="Node">SELECT * FROM nodes WHERE id = #{id}</select>
              <update id="detach">UPDATE nodes SET parent_id = NULL WHERE id = #{id}</update>
            </mapper>
            XML);
        self::assertSame([HierarchyNode::class, \stdClass::class], array_keys($mapping->writes->graph->lookupWriteTargets));
        self::assertSame(['Node.parent' => 1], $mapping->select('node')->relations->depths);
    }

    public function testCompositionRechecksTheSelectedSqlAndFetchProfiles(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Hierarchy">
              <resultMap id="Node" type="Test\Unit\HierarchyNode">
                <id property="id" column="id"/>
                <association property="parent" select="node" column="id" fetchProfile="withParent"/>
              </resultMap>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $interface = HierarchyQueries::class;
        $hybrid = new Mapper('Test\Hierarchy');
        self::assertNull($compiler->compileXml($xml, $interface, hybrid: $hybrid)->select('node')->relations);
        $draft = (new MapperXmlParser())->parseDraft($xml, $interface, fetchProfile: 'withParent');
        (new AttributeParser())->collectInto($draft, $interface);
        foreach ([
            fn() => $compiler->compileXml($xml, $interface, fetchProfile: 'withParent', hybrid: $hybrid),
            fn() => $compiler->validateDraft($draft),
            fn() => $compiler->compileDraft($draft),
        ] as $check) {
            try {
                $check();
                self::fail('Unbounded secondary read in hybrid input');
            } catch (MappingException $error) {
                self::assertSame(4, $error->xmlLine);
                self::assertSame('parent', $error->definitionProperty);
                self::assertStringContainsString('Node.parent', $error->description);
                self::assertStringContainsString('select node', $error->description);
            }
        }
    }

    public function testProfileUsesOnlyTheActualBatchTargetRegardlessOfTheWriteMap(): void
    {
        $xml = <<<'XML'
            <mapper namespace="App\Switches" interface="Test\Unit\BatchProfiles">
              <resultMap id="Root" type="App\Root">
                <id property="id" column="id"/>
                <collection property="items" resultMap="Root" column="id" select="one" batch="true" keyComparison="exactInteger" selectBatchId="many"/>
              </resultMap>
              <resultMap id="Leaf" type="App\Leaf"><id property="id" column="id"/></resultMap>
              <select id="roots" resultMap="Root">SELECT id FROM roots</select>
              <select id="one" profile="loop" resultMap="Root">SELECT id FROM roots WHERE id=#{id}</select>
              <select id="one" resultMap="Leaf">SELECT id FROM leaves WHERE id=#{id}</select>
              <select id="many" resultMap="Leaf">SELECT id FROM leaves WHERE id IN
                <foreach collection="ids" item="id" open="(" close=")" separator=",">#{id}</foreach>
              </select>
              <select id="many" profile="loop" resultMap="Root">SELECT id FROM roots WHERE id IN
                <foreach collection="ids" item="id" open="(" close=")" separator=",">#{id}</foreach>
              </select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $before = $compiler->compileXml($xml);
        self::assertNull($before->select('many')->relations);
        self::assertSame('many', $before->select('roots')->relations->selects[0]->load->batchSelectId);
        try {
            $compiler->compileXml($xml, profile: 'loop');
            self::fail('Missed selected batch cycle');
        } catch (MappingException $error) {
            self::assertStringContainsString('Root.items', $error->description);
            self::assertStringContainsString('batch many', $error->description);
            self::assertSame('loop', $error->statementProfile);
        }
        self::assertEquals($before->select('roots')->relations, $compiler->compileXml($xml)->select('roots')->relations);
    }
}
