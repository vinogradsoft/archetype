<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Parser\MapperXmlParser;
use PHPUnit\Framework\TestCase;

final class CollectionCachePlanTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../fixtures/xml/codegen/codegen-post-select-collection-cache.xml';

    public function testCrudAndTypeIndexesUseTheSameRelationForBothSides(): void
    {
        $mapper = (new MapperXmlParser())->parseFile(self::FIXTURE);
        $plan = (new L2CollectionCachePlanner(new GeneratorContext()))->plan($mapper);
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
        $mapper = (new MapperXmlParser())->parseFile(self::FIXTURE);
        $post = $mapper->getResultMap('PostMap');
        $alias = new ResultMapIr('OtherPost', '\\' . $post->getType(), deleteId: 'deletePost');
        foreach ($post->getFields() as $field) {
            $alias->addField($field);
        }
        $alias->addCollection($post->getCollections()[0]);
        $mapper->addResultMap($alias);

        $plan = (new L2CollectionCachePlanner(new GeneratorContext()))->plan($mapper);
        self::assertCount(1, $plan->relations);
        self::assertSame(['PostMap', 'OtherPost'], array_column($plan->ownerCrudByStatement['deletePost'], 'mapId'));
        self::assertSame(['PostMap'], array_column($plan->ownerCrudByStatement['updatePost'], 'mapId'));
        self::assertTrue($plan->affectsType($alias->getType()));
    }

    public function testNonCachedMapperHasNoEvictionTargets(): void
    {
        $mapper = new MapperIr('App\Test');
        $mapper->addResultMap(new ResultMapIr('Item', 'App\Test\Item', updateId: 'updateItem'));
        $plan = (new L2CollectionCachePlanner(new GeneratorContext()))->plan($mapper);

        self::assertSame([], $plan->relations);
        self::assertSame([], $plan->ownerCrudByStatement);
        self::assertSame([], $plan->targetCrudByStatement);
        self::assertSame([], $plan->mutationsByStatement);
        self::assertFalse($plan->affectsType('App\Test\Item'));
    }

    public function testGeneratingTheSameMapperAgainUsesItsCurrentRelations(): void
    {
        $parser = new MapperXmlParser();
        $full = $parser->parseFile(self::FIXTURE);
        $withoutCollection = preg_replace('~<collection\b[^>]*/>~', '', file_get_contents(self::FIXTURE));
        $mapper = $parser->parseString($withoutCollection);
        $generator = new StubGenerator();
        $before = $generator->generate($mapper);

        $mapper->getResultMap('PostMap')->addCollection($full->getResultMap('PostMap')->getCollections()[0]);
        $after = $generator->generate($mapper);

        self::assertNotSame($before, $after);
        self::assertSame((new StubGenerator())->generate($full), $after);
    }
}
