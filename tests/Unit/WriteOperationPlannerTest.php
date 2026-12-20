<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\BatchEmissionPath;
use Archetype\Codegen\Planning\CrudEmissionPath;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\KeySourceKind;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\MapWritePlan;
use Archetype\Codegen\Planning\OwnedAction;
use Archetype\Codegen\Planning\OwnedBatchPlanner;
use Archetype\Codegen\Planning\OwnedBatchWriteStep;
use Archetype\Codegen\Planning\OwnedChildWriteStep;
use Archetype\Codegen\Planning\RelationMutationEmissionPath;
use Archetype\Codegen\Planning\RelationWriteTarget;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\UpdateFieldPlanner;
use Archetype\Codegen\Planning\WriteGraphEmissionPath;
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
        self::assertSame('version', $step->version->property);
        self::assertNull($step->version->setter);
    }

    public function testJoinedTablesKeepSignatureOrderAndReverseDeleteOrder(): void
    {
        $map = $this->plan('codegen/codegen-jti', 'DogMap');
        self::assertSame('updateAnimal', $map->fields->fullOnlyStatement);
        self::assertNull($map->update->partialSnapshot);
        self::assertSame(['insertAnimal', 'insertDog'], array_column($map->insert->steps, 'method'));
        self::assertSame(['updateAnimal', 'updateDog'], array_column($map->update->steps, 'method'));
        self::assertSame(['deleteDog', 'deleteAnimal'], array_column($map->delete->steps, 'method'));
        self::assertSame(SnapshotAction::EVICT, $map->delete->snapshot);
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
        $direct = $this->compile($fixture)->dml('updateComment')->direct->targets[0];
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
        $direct = $this->compile($fixture)->dml('updateComment')->direct->targets[0];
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
        $plan = $this->compile('codegen/codegen-post-select-collection-cache');
        self::assertSame(SnapshotAction::NONE, $plan->dml('updatePost')->direct->owners[0]->snapshot);
        self::assertSame(SnapshotAction::REMOVE, $plan->dml('deletePost')->direct->owners[0]->snapshot);
        $delete = $plan->dml('deleteComment')->direct->targets[0];
        self::assertSame(SnapshotAction::REMOVE, $delete->snapshot);
        self::assertSame(CrudEmissionPath::DELETE_LOOKUP_ONLY, $delete->emission->path);
        self::assertNull($delete->current);
        self::assertNull($delete->snapshotFields);
        self::assertSame(KeySourceKind::SCALAR_PARAM, $delete->recovery->paramSources[0]['sourceKind']);
    }

    public function testLinkUsesOwnerAndBatchMoveNeedsBothKeys(): void
    {
        $links = $this->compile('codegen/codegen-relation-link-collection-cache');
        $link = $links->dml('linkUserProject')->direct->relations[0];
        self::assertSame(RelationMutationEmissionPath::OWNER_CURRENT, $link->path);
        self::assertSame('user', $link->arguments->paramSources[0]['sourceParam']);
        self::assertNull($link->lookup);

        $batches = $this->compile('codegen/codegen-relation-update-batch-collection-cache');
        $move = $batches->dml('updateProjectsBatch')->direct->relations[0];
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
        self::assertSame('unlinkUserProjects', $link['unlinkByOwner']->statementId);
        self::assertNull($link['unlink']);
    }

    public function testGraphPlansTheOwnedBatchSnapshotMaskFromTheChildMap(): void
    {
        $mapping = $this->compile('codegen/codegen-relation-update-batch-collection-cache');
        $write = $mapping->writes->operations['UserMap'];
        self::assertNull($write->update);
        self::assertSame([], $write->relations->updateBefore);
        self::assertCount(1, $write->relations->updateAfter);
        $step = $write->relations->updateAfter[0];
        self::assertInstanceOf(OwnedBatchWriteStep::class, $step);
        self::assertSame('projects', $step->relation->getProperty());
        self::assertSame($mapping->mapper->getResultMap('ProjectMap'), $step->target->map);
        self::assertSame([$step->target->map->getType()], $step->target->types);
        self::assertSame(OwnedAction::Update, $step->action);
        self::assertSame('updateProjectsBatch', $step->statementId);
        self::assertSame(1000, $step->chunkSize);
        self::assertTrue($step->checkDuplicateIds);
        self::assertSame(SnapshotAction::MERGE, $step->snapshot);
        self::assertSame(['userId' => true, 'name' => true], $step->mask);
    }

    public function testOwnerDeclaredFirstCanUpdateChildrenBeforeItself(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-relation-update-batch-collection-cache.xml');
        $xml = preg_replace('~(<resultMap id="ProjectMap".*?</resultMap>)\s*(<resultMap id="UserMap".*?</resultMap>)~s', '$2$1', $xml);
        $xml = str_replace('ownership="owned"', 'ownership="owned" batchChunk="7" insertOrder="before"', $xml);
        $mapping = (new MappingCompiler())->compileXml($xml);
        self::assertSame(['UserMap', 'ProjectMap'], array_keys($mapping->writes->operations));
        $relations = $mapping->writes->operations['UserMap']->relations;
        self::assertSame([], $relations->updateAfter);
        self::assertCount(1, $relations->updateBefore);
        $step = $relations->updateBefore[0];
        self::assertSame(7, $step->chunkSize);
        self::assertSame(SnapshotAction::MERGE, $step->snapshot);
        self::assertSame(['userId' => true, 'name' => true], $step->mask);
    }

    public function testComputedBatchStillWritesAndEvictsTheAffectedKeys(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-relation-update-batch-collection-cache.xml');
        $xml = str_replace('THEN #{item.name}', 'THEN UPPER(#{item.name})', $xml);
        $mapping = (new MappingCompiler())->compileXml($xml);
        $relations = $mapping->writes->operations['UserMap']->relations;
        self::assertSame([], $relations->updateBefore);
        self::assertCount(1, $relations->updateAfter);
        $step = $relations->updateAfter[0];
        self::assertSame('updateProjectsBatch', $step->statementId);
        self::assertSame(SnapshotAction::EVICT, $step->snapshot);
        self::assertNull($step->mask);
    }

    public function testInsertBeforeOwnerReversesToDeleteAfterOwner(): void
    {
        $insert = $this->plan('write-graph/write-graph-insert-batch', 'UserMap')->relations;
        self::assertSame([], $insert->insertAfter);
        $first = $insert->insertBefore[0];
        self::assertSame(OwnedAction::Insert, $first->action);
        self::assertSame('insertProjectsBatch', $first->statementId);
        self::assertSame(SnapshotAction::REPLACE, $first->snapshot);
        self::assertTrue($first->checkDuplicateIds);

        $delete = $this->plan('write-graph/write-graph-delete-batch', 'UserMap')->relations;
        self::assertSame([], $delete->deleteBefore);
        $last = $delete->deleteAfter[0];
        self::assertSame(OwnedAction::Delete, $last->action);
        self::assertSame('deleteProjectsBatch', $last->statementId);
        self::assertSame(SnapshotAction::EVICT, $last->snapshot);
        self::assertFalse($last->checkDuplicateIds);
    }

    public function testAnUnkeyedBatchDoesNotPrepareManagedState(): void
    {
        // XML collections with an explicit resultMap require an ID. Exercise the planner in isolation.
        $mapping = $this->compile('write-graph/write-graph-insert-batch');
        $step = $mapping->writes->operations['UserMap']->relations->insertBefore[0];
        $map = new ResultMapIr('ProjectMap', $step->target->map->getType());
        $unkeyed = OwnedBatchPlanner::plan(
            $step->relation, new RelationWriteTarget($map, [$map->getType()], null), OwnedAction::Insert,
            $mapping->mapper->getStatement($step->statementId), UpdateFieldPlanner::plan($mapping->mapper, $map, []),
        );
        self::assertSame('insertProjectsBatch', $unkeyed->statementId);
        self::assertSame(SnapshotAction::NONE, $unkeyed->snapshot);
        self::assertFalse($unkeyed->checkDuplicateIds);
        self::assertNull($unkeyed->mask);
    }

    public function testDetachBatchPreservesTheStatementKindForDuplicateChecks(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/write-graph/write-graph-detach-batch.xml');
        $update = preg_replace(
            '~<delete id="detachProjectsBatch">\s*DELETE FROM user_projects(.*?)</delete>~s',
            '<update id="detachProjectsBatch">UPDATE user_projects SET user_id = NULL$1</update>',
            $xml,
        );
        $compiler = new MappingCompiler();
        foreach ([$xml, $update] as $source) {
            $relations = $compiler->compileXml($source)->writes->operations['UserMap']->relations;
            self::assertSame([], $relations->deleteBefore);
            self::assertSame([], $relations->deleteAfter);
            $step = $relations->detach[0];
            self::assertSame(OwnedAction::Detach, $step->action);
            self::assertSame('detachProjectsBatch', $step->statementId);
            self::assertSame($source === $update, $step->checkDuplicateIds);
            self::assertSame(SnapshotAction::EVICT, $step->snapshot);
            self::assertNull($step->mask);
        }
    }

    public function testDetachAndOrphanRemovalKeepTheTargetEvenWhenOnlyTheOwnerIsBound(): void
    {
        $relations = $this->plan('codegen/codegen-relation-detach-collection-cache', 'UserMap')->relations;
        [$all, $one] = $relations->detach;
        self::assertSame('detachUserProjects', $all->statementId);
        self::assertFalse($all->needsChild);
        self::assertSame(SnapshotAction::EVICT_TYPE, $all->snapshot);
        self::assertSame('detachUserProject', $one->statementId);
        self::assertTrue($one->needsChild);
        self::assertSame(SnapshotAction::EVICT, $one->snapshot);
        self::assertSame($all->target->map, $one->target->map);

        $mapping = $this->compile('codegen/codegen-relation-orphan-removal-by-owner-collection-cache');
        $relations = $mapping->writes->operations['UserMap']->relations;
        self::assertSame([], $relations->orphanItems);
        $owner = array_values($relations->orphanOwners)[0];
        self::assertSame($mapping->mapper->getResultMap('ProjectMap'), $owner->target->map);
        self::assertSame(['id' => ['child' => false, 'property' => 'id']], $owner->arguments);
        self::assertFalse($owner->needsChild);
        self::assertSame(SnapshotAction::EVICT_TYPE, $owner->snapshot);
        self::assertArrayNotHasKey('projects', $mapping->objects->results['UserMap']->additionalReads);
    }

    public function testOrphanItemsUseTheSameChildMethodOrBatchAsCascadeDelete(): void
    {
        $single = $this->plan('write-graph/write-graph-orphan-removal', 'UserMap')->relations;
        $child = array_values($single->orphanItems)[0];
        self::assertInstanceOf(OwnedChildWriteStep::class, $child);
        self::assertSame('deleteProjectGraph', $child->method);
        self::assertSame($single->deleteBefore[0], $child);

        $batch = $this->plan('write-graph/write-graph-orphan-removal-batch', 'UserMap')->relations;
        $items = array_values($batch->orphanItems)[0];
        self::assertInstanceOf(OwnedBatchWriteStep::class, $items);
        self::assertSame('deleteProjectsBatch', $items->statementId);
        self::assertSame($batch->deleteBefore[0], $items);
    }

    public function testEveryReplacementIsReadAndCheckedBeforeTheFirstUnlink(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-relation-link-collection-cache.xml');
        $xml = preg_replace_callback('~<collection\b.*?/>~s', static fn(array $match): string =>
            $match[0] . str_replace(['"projects"', 'users.projects'], ['"backup"', 'users.backup'], $match[0]), $xml);
        $mapping = (new MappingCompiler())->compileXml($xml);
        self::assertTrue($mapping->writes->graph->enabled);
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

    private function compile(string $fixture): CompiledMapping
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/' . $fixture . '.xml');
        return (new MappingCompiler())->compileXml($xml);
    }

    private function plan(string $fixture, string $id): MapWritePlan
    {
        return $this->compile($fixture)->writes->operations[$id];
    }
}
