<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Generator\Planner\BatchEmissionPath;
use Archetype\Codegen\Generator\Planner\CrudEmissionPath;
use Archetype\Codegen\Generator\Planner\DirectWritePlan;
use Archetype\Codegen\Generator\Planner\GraphArgument;
use Archetype\Codegen\Generator\Planner\KeySourceKind;
use Archetype\Codegen\Generator\Planner\LinkAction;
use Archetype\Codegen\Generator\Planner\MapWritePlan;
use Archetype\Codegen\Generator\Planner\RelationMutationEmissionPath;
use Archetype\Codegen\Generator\Planner\SnapshotAction;
use Archetype\Codegen\Generator\Planner\WriteGraphEmissionPath;
use Archetype\Codegen\MappingCompiler;
use PHPUnit\Framework\TestCase;

final class WriteOperationPlannerTest extends TestCase
{
    public function testOptimisticUpdatesShareStepsAndMergeOnlySelectedFields(): void
    {
        $map = $this->plan('examples/optimistic-lock-fields', 'UserMap');
        $update = $map->update;
        self::assertNotNull($update);
        self::assertSame(SnapshotAction::REPLACE, $update->snapshot);
        self::assertSame(SnapshotAction::MERGE, $update->partialSnapshot);
        self::assertSame('version', $update->partialVersion);
        self::assertCount(1, $update->steps);
        $step = $update->steps[0];
        self::assertSame(['user' => GraphArgument::ENTITY, 'fields' => GraphArgument::FIELDS], $step->arguments);
        self::assertSame(['name' => true, 'version' => true], $step->mask);
        self::assertFalse($step->restrictPartialMask);
        self::assertFalse($step->viaMapper);
        self::assertTrue($step->checkRowCount);
        self::assertSame('version', $step->versionProperty);
    }

    public function testJoinedTablesKeepSignatureOrderAndReverseDeleteOrder(): void
    {
        $map = $this->plan('codegen/codegen-jti', 'DogMap');
        self::assertSame('updateAnimal', $map->fields->fullOnlyStatement);
        self::assertNull($map->update->partialSnapshot);
        self::assertSame(['insertAnimal', 'insertDog'], array_column($map->insert->steps, 'method'));
        self::assertSame(['updateAnimal', 'updateDog'], array_column($map->update->steps, 'method'));
        self::assertSame(['deleteDog', 'deleteAnimal'], array_column($map->delete->steps, 'method'));
        self::assertSame(SnapshotAction::REMOVE, $map->delete->snapshot);
        [$animal, $dog] = $map->update->steps;
        self::assertSame(['id' => 'id', 'type' => 'type', 'name' => 'name'], $animal->arguments);
        self::assertTrue($animal->viaMapper);
        self::assertFalse($animal->checkSnapshot);
        self::assertTrue($dog->checkSnapshot);
        self::assertFalse($dog->checkRowCount);
        self::assertNull($map->refresh);
    }

    public function testReadWriteCacheUsesGraphHelperAndPrimaryKeyRefresh(): void
    {
        $map = $this->plan('codegen/codegen-user-entity-cache-readwrite', 'UserMap');
        self::assertSame('executeInsertUserDml', $map->insert->steps[0]->method);
        self::assertSame('getUser', $map->refresh->statementId);
        self::assertSame([['paramName' => 'id', 'property' => 'id']], $map->refresh->paramPropertyMap);
    }

    public function testGuardedUpdateKeepsTheCollectionMaskAndOldKeyFallback(): void
    {
        $map = $this->plan('codegen/codegen-post-select-collection-cache-graph-fields-guarded', 'CommentMap');
        $update = $map->update;
        self::assertSame(['postId' => true, 'body' => true], $update->collectionMask);
        self::assertCount(1, $update->evictions);
        $eviction = $update->evictions[0];
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED, $eviction->path);
        self::assertSame(['postId' => 'postId'], $eviction->currentProperties);
        self::assertContains('postId', $eviction->maskFields['postId']);
    }

    public function testDirectMoveDropsTheSnapshotWhileTheGraphReplacesIt(): void
    {
        $fixture = 'codegen/codegen-post-select-collection-cache-quoted';
        $direct = $this->direct($fixture)->targets['updateComment'][0];
        $graph = $this->plan($fixture, 'CommentMap')->update;
        self::assertSame(SnapshotAction::REMOVE_IF_KEY_CHANGED, $direct->snapshot);
        self::assertSame(SnapshotAction::REPLACE, $graph->snapshot);
        self::assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE, $direct->emission->path);
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL, $graph->evictions[0]->path);
        self::assertSame($graph->evictions[0]->snapshotFields, $direct->snapshotFields);
        self::assertSame('id', $direct->identity->paramSources[0]['property']);
        self::assertSame('postId', $direct->current->paramSources[0]['property']);
        self::assertSame(KeySourceKind::WRITE_MAP_OBJECT_READ, $direct->recovery->paramSources[0]['sourceKind']);
        self::assertSame('oldPostId', $direct->recovery->paramSources[0]['property']);
        self::assertSame(['postId' => 'oldPostId'], $graph->evictions[0]->whereProperties);
        self::assertNull($direct->lookup);
    }

    public function testDirectAndGraphRecoveryOnlyNeedTheLookupOnSnapshotMiss(): void
    {
        $fixture = 'codegen/codegen-post-select-collection-cache-graph-fields';
        $direct = $this->direct($fixture)->targets['updateComment'][0];
        $graph = $this->plan($fixture, 'CommentMap')->update;
        self::assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, $direct->emission->path);
        self::assertSame(WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL, $graph->evictions[0]->path);
        self::assertSame('findCommentById', $direct->lookup->statementId);
        self::assertSame($graph->evictions[0]->lookup->statementId, $direct->lookup->statementId);
        self::assertSame(KeySourceKind::RESULT_MAP_OBJECT_READ, $direct->recovery->paramSources[0]['sourceKind']);
        self::assertSame('comment', $direct->recovery->paramSources[0]['sourceParam']);
        self::assertSame('id', $direct->recovery->paramSources[0]['property']);
        self::assertSame(SnapshotAction::MERGE, $graph->partialSnapshot);
    }

    public function testStableOwnerAndDeleteOnlyUseTheRequiredSources(): void
    {
        $plan = $this->direct('codegen/codegen-post-select-collection-cache');
        self::assertSame(SnapshotAction::NONE, $plan->owners['updatePost'][0]->snapshot);
        self::assertSame(SnapshotAction::REMOVE, $plan->owners['deletePost'][0]->snapshot);
        $delete = $plan->targets['deleteComment'][0];
        self::assertSame(SnapshotAction::REMOVE, $delete->snapshot);
        self::assertSame(CrudEmissionPath::DELETE_LOOKUP_ONLY, $delete->emission->path);
        self::assertNull($delete->current);
        self::assertNull($delete->snapshotFields);
        self::assertSame(KeySourceKind::SCALAR_PARAM, $delete->recovery->paramSources[0]['sourceKind']);
    }

    public function testLinkUsesOwnerAndBatchMoveNeedsBothKeys(): void
    {
        $links = $this->direct('codegen/codegen-relation-link-collection-cache');
        $link = $links->relations['linkUserProject'][0];
        self::assertSame(RelationMutationEmissionPath::OWNER_CURRENT, $link->path);
        self::assertSame('user', $link->arguments->paramSources[0]['sourceParam']);
        self::assertNull($link->lookup);

        $batches = $this->direct('codegen/codegen-relation-update-batch-collection-cache');
        $move = $batches->relations['updateProjectsBatch'][0];
        self::assertSame(BatchEmissionPath::UPDATE_DUAL, $move->path);
        self::assertSame('items', $move->batchParam);
        self::assertSame(['userId' => 'userId'], $move->current->paramProperties);
        self::assertSame('findProjectById', $move->lookup->statementId);
    }

    public function testGraphPlansTheLinkArgumentsAndReadsChildrenBeforeReplacingLinks(): void
    {
        $write = $this->plan('codegen/codegen-relation-link-collection-cache', 'UserMap');
        $link = $write->relations->links[0];
        self::assertTrue($link['link']->needsChild);
        self::assertSame([
            'user' => ['child' => false, 'property' => null],
            'project' => ['child' => true, 'property' => null],
        ], $link['link']->arguments);
        self::assertFalse($link['unlinkByOwner']->needsChild);
        self::assertSame('unlinkUserProjects', $link['unlinkByOwner']->statement->getId());
        self::assertNull($link['unlink']);
    }

    public function testGraphPlansTheOwnedBatchSnapshotMaskFromTheChildMap(): void
    {
        $write = $this->plan('codegen/codegen-relation-update-batch-collection-cache', 'UserMap');
        self::assertSame(['projects' => ['userId' => true, 'name' => true]], $write->relations->updateMasks);
    }

    public function testEveryReplacementIsReadAndCheckedBeforeTheFirstUnlink(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-relation-link-collection-cache.xml');
        $xml = preg_replace_callback('~<collection\b.*?/>~s', static fn(array $match): string =>
            $match[0] . str_replace(['"projects"', 'users.projects'], ['"backup"', 'users.backup'], $match[0]), $xml);
        $mapping = (new MappingCompiler())->compileXml($xml);
        self::assertSame($mapping->writeGraph, $mapping->writes->graph);
        $updates = $mapping->writes->operations['UserMap']->relations->linkUpdates;
        self::assertSame([
            LinkAction::ReadAndValidate, LinkAction::ReadAndValidate,
            LinkAction::UnlinkByOwner, LinkAction::Link, LinkAction::UnlinkByOwner, LinkAction::Link,
        ], array_column($updates, 'action'));
        self::assertSame([1, 2, 1, 1, 2, 2], array_column($updates, 'position'));
        self::assertTrue($updates[3]->prepared);
        self::assertTrue($updates[5]->prepared);
        self::assertSame($updates[0]->operation, $updates[3]->operation);
        self::assertSame($updates[1]->operation, $updates[5]->operation);
    }

    private function direct(string $fixture): DirectWritePlan
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/' . $fixture . '.xml');
        return (new MappingCompiler())->compileXml($xml)->writes->direct;
    }

    private function plan(string $fixture, string $id): MapWritePlan
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/' . $fixture . '.xml');
        return (new MappingCompiler())->compileXml($xml)->writes->operations[$id];
    }
}
