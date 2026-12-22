<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Linking\MapperLinker;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Planning\L2CollectionCachePlanner;
use PHPUnit\Framework\TestCase;

final class CollectionCachePlanTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../fixtures/xml/codegen/codegen-post-select-collection-cache.xml';

    public function testCrudAndTypeIndexesUseTheSameRelationForBothSides(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents(self::FIXTURE));
        $linked = (new MapperLinker())->link($draft->mapper);
        $mapper = $linked->mapper;
        $plan = (new L2CollectionCachePlanner())->plan($linked);
        $post = $mapper->getResultMap('PostMap')->getType();
        $comment = $mapper->getResultMap('CommentMap')->getType();
        $id = $post . '::comments';

        self::assertSame([$id], array_keys($plan->relations));
        self::assertSame([$post => [$id]], $plan->ownerIdsByType);
        self::assertSame([$comment => [$id]], $plan->targetIdsByType);
        self::assertSame([['relationId' => $id, 'mapId' => 'PostMap']], $plan->ownerCrudByStatement['deletePost']);
        self::assertSame([['relationId' => $id, 'mapId' => 'CommentMap']], $plan->targetCrudByStatement['deleteComment']);
        self::assertArrayNotHasKey('deleteComment', $plan->ownerCrudByStatement);
        self::assertArrayNotHasKey('deletePost', $plan->targetCrudByStatement);
    }

    public function testSharedTypeKeepsBindingsForEveryMapWithoutDuplicatingCacheKeys(): void
    {
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents(self::FIXTURE));
        $post = $draft->mapper->getResultMap('PostMap');
        $alias = new ResultMapIr('OtherPost', '\\' . $post->getType(), deleteId: 'deletePost');
        foreach ($post->getFields() as $field) {
            $alias->addField($field);
        }
        $alias->addCollection($post->getCollections()[0]);
        $draft->mapper->addResultMap($alias);
        $mapper = $draft->mapper;

        $plan = (new L2CollectionCachePlanner())->plan((new MapperLinker())->link($mapper));
        self::assertCount(1, $plan->relations);
        self::assertSame(['PostMap', 'OtherPost'], array_column($plan->ownerCrudByStatement['deletePost'], 'mapId'));
        self::assertSame(['PostMap'], array_column($plan->ownerCrudByStatement['updatePost'], 'mapId'));
        self::assertTrue($plan->affectsType($alias->getType()));
    }

    public function testNonCachedMapperHasNoEvictionTargets(): void
    {
        $mapper = new MapperIr('App\Test');
        $mapper->addResultMap(new ResultMapIr('Item', 'App\Test\Item', updateId: 'updateItem'));
        $plan = (new L2CollectionCachePlanner())->plan((new MapperLinker())->link($mapper));

        self::assertSame([], $plan->relations);
        self::assertSame([], $plan->ownerCrudByStatement);
        self::assertSame([], $plan->targetCrudByStatement);
        self::assertSame([], $plan->mutationsByStatement);
        self::assertFalse($plan->affectsType('App\Test\Item'));
    }

    public function testDraftCompositionBeforeCompilationIncludesTheAddedRelation(): void
    {
        $compiler = new MappingCompiler();
        $full = $compiler->compileFile(self::FIXTURE);
        $withoutCollection = preg_replace('~<collection\b[^>]*/>~', '', file_get_contents(self::FIXTURE));
        $initial = $compiler->compileXml($withoutCollection);
        $draft = (new MapperXmlParser())->parseDraft($withoutCollection);
        $draft->mapper->getResultMap('PostMap')->addCollection($full->mapper->getResultMap('PostMap')->getCollections()[0]);
        $generator = new StubGenerator();
        $after = $generator->generate((new MappingCompiler())->compileDraft($draft))->all();
        self::assertNotSame($generator->generate($initial)->all(), $after);
        self::assertSame($generator->generate($full)->all(), $after);
    }
}
