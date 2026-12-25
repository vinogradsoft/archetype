<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Planning\BatchEmissionPath;
use Archetype\Codegen\Planning\CascadeGuard;
use Archetype\Codegen\Planning\CrudEmissionPath;
use Archetype\Codegen\Planning\GraphArgument;
use Archetype\Codegen\Planning\KeySourceKind;
use Archetype\Codegen\Planning\LinkAction;
use Archetype\Codegen\Planning\LinkUpdateStep;
use Archetype\Codegen\Planning\MapWritePlan;
use Archetype\Codegen\Planning\OwnedAction;
use Archetype\Codegen\Planning\OwnedBatchPlanner;
use Archetype\Codegen\Planning\OwnedBatchWriteStep;
use Archetype\Codegen\Planning\OwnedChildWriteStep;
use Archetype\Codegen\Planning\PropertyReadKind;
use Archetype\Codegen\Planning\RelationMutationEmissionPath;
use Archetype\Codegen\Planning\RelationWriteTarget;
use Archetype\Codegen\Planning\SnapshotAction;
use Archetype\Codegen\Planning\UpdateFieldPlan;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;

final class WriteOperationPlannerTest extends TestCase
{
    public function testStaticAndMaskedUpdatesShareOnlyTheirProvenFieldsWithTheGraph(): void
    {
        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            foreach (['' => false, '-graph-fields' => true] as $suffix => $masked) {
                $path = __DIR__ . "/../fixtures/xml/codegen/codegen-post-select-collection-cache{$suffix}.xml";
                $mapping = (new MappingCompiler())->compileFile($path, dialect: $dialect);
                $statement = $mapping->dml('updateComment');
                $graph = $mapping->writes->operations['CommentMap']->update;
                self::assertNotNull($statement->singleRow);
                self::assertSame($statement->singleRow, $graph->singleRow);
                self::assertSame(SnapshotAction::MERGE, $graph->snapshot);
                self::assertSame('comment', $statement->singleRow->argument);
                self::assertSame(['comment__id'], $statement->singleRow->keyBindings);
                self::assertSame(['postId' => 'comment__postId', 'body' => 'comment__body'], $statement->singleRow->fields);
                self::assertSame($masked, $statement->singleRow->masked);
                self::assertTrue($statement->checkRowCount);
                self::assertFalse($statement->invalidatesLookups);
                self::assertSame(SnapshotAction::NONE, $statement->collectionSnapshot($statement->direct->targets[0]));
            }
        }
    }

    public static function unprovenWrites(): iterable
    {
        yield 'different client' => ['<update id="changeTemperature"', '<update client="archive" id="changeTemperature"'];
        yield 'different table case' => ['UPDATE stations', 'UPDATE Stations'];
        yield 'another read source' => ['FROM stations ORDER BY', 'FROM archive ORDER BY'];
        yield 'aliased expression' => ['id, degrees_c FROM', 'id, degrees_f AS degrees_c FROM'];
        yield 'combined sources' => ['FROM stations ORDER BY', 'FROM stations UNION SELECT id, degrees_c FROM archive ORDER BY'];
        yield 'misleading assignment' => ['degrees_c = #{station.temperature}', 'degrees_c = #{station.id}'];
        yield 'other column' => ['degrees_c = #{station.temperature}', 'degrees_f = #{station.temperature}'];
        yield 'extra statement' => ['WHERE id = #{station.id}', 'WHERE id = #{station.id}; DELETE FROM stations'];
        yield 'computed predicate' => ['WHERE id = #{station.id}', 'WHERE id = #{station.id} + 1'];
    }

    /** @dataProvider unprovenWrites */
    public function testOneCrudReferenceAloneCannotProveTheWrite(string $from, string $to): void
    {
        $xml = str_replace(' lookup="primaryKey"', '', file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-managed-stations.xml'));
        $statement = (new MappingCompiler())->compileXml(str_replace($from, $to, $xml))->dml('changeTemperature');
        self::assertNull($statement->singleRow);
        self::assertTrue($statement->invalidatesLookups);
    }

    public function testTheMaskCannotConfirmAValueFromAnotherBranch(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields.xml');
        $swapped = strtr($xml, ['fields.body' => 'fields.postId', 'fields.postId' => 'fields.body']);
        $statement = (new MappingCompiler())->compileXml($swapped)->dml('updateComment');
        self::assertNull($statement->singleRow);
        self::assertSame(SnapshotAction::REMOVE_IF_KEY_CHANGED, $statement->collectionSnapshot($statement->direct->targets[0]));
    }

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
        self::assertSame(['executeInsertAnimalDml', 'executeInsertDogDml'], array_column($map->insert->steps, 'method'));
        self::assertSame(['executeUpdateAnimalDml', 'executeUpdateDogDml'], array_column($map->update->steps, 'method'));
        self::assertSame(['executeDeleteDogDml', 'executeDeleteAnimalDml'], array_column($map->delete->steps, 'method'));
        self::assertSame(SnapshotAction::EVICT, $map->delete->snapshot);
        [$animal, $dog] = $map->update->steps;
        self::assertSame(['id' => 'id', 'type' => 'type', 'name' => 'name'], $animal->arguments);
        self::assertTrue($animal->viaMapper);
        self::assertFalse($animal->checkSnapshot);
        self::assertTrue($dog->checkSnapshot);
        self::assertFalse($dog->checkRowCount);
        self::assertNull($map->refreshFor($map->insert->client));
    }

    public function testReadWriteCacheUsesGraphHelperAndPrimaryKeyRefresh(): void
    {
        $map = $this->plan('codegen/codegen-user-entity-cache-readwrite', 'UserMap');
        self::assertSame('executeInsertUserDml', $map->insert->steps[0]->method);
        $refresh = $map->refreshFor($map->insert->client);
        self::assertSame($refresh, $map->refreshFor($map->update->client));
        self::assertSame('getUser', $refresh->statementId);
        self::assertSame([['paramName' => 'id', 'property' => 'id', 'column' => 'id', 'type' => 'int']], $refresh->arguments);
    }

    public function testGuardedUpdateKeepsTheCollectionMaskAndOldKeyFallback(): void
    {
        $map = $this->plan('codegen/codegen-post-select-collection-cache-graph-fields-guarded', 'CommentMap');
        $update = $map->update;
        self::assertSame(['postId' => true, 'body' => true], $update->collectionMask);
        self::assertCount(1, $update->evictions);
        $eviction = $update->evictions[0];
        self::assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED, $eviction->path);
        self::assertSame(['postId' => 'postId'], array_column($eviction->current->paramSources, 'property', 'paramName'));
        self::assertTrue($update->readsCollectionSnapshot);
        self::assertSame(['postId'], $eviction->guardFields);
        self::assertSame(['postId' => 'post_id'], $eviction->columns);
        self::assertContains('postId', $eviction->maskFields['postId']);
    }

    public function testDirectMoveWithAnExtraPredicateDropsTheSnapshotWhileTheGraphReplacesIt(): void
    {
        $fixture = 'codegen/codegen-post-select-collection-cache-quoted';
        $statement = $this->compile($fixture)->dml('updateComment');
        $direct = $statement->direct->targets[0];
        $graph = $this->plan($fixture, 'CommentMap')->update;
        self::assertNull($statement->singleRow);
        self::assertSame(SnapshotAction::REMOVE_IF_KEY_CHANGED, $statement->collectionSnapshot($direct));
        self::assertSame(SnapshotAction::REPLACE, $graph->snapshot);
        self::assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE, $direct->path);
        self::assertSame($direct->path, $graph->evictions[0]->path);
        self::assertSame($graph->evictions[0]->snapshotFields, $direct->snapshotFields);
        self::assertSame('id', $direct->identity->paramSources[0]['property']);
        self::assertSame('postId', $direct->current->paramSources[0]['property']);
        self::assertSame(KeySourceKind::WRITE_MAP_OBJECT_READ, $direct->recovery->paramSources[0]['sourceKind']);
        self::assertSame('oldPostId', $direct->recovery->paramSources[0]['property']);
        self::assertSame(['postId' => 'oldPostId'], array_column($graph->evictions[0]->recovery->paramSources, 'property', 'paramName'));
        self::assertNull($direct->lookup);
    }

    public function testDirectAndGraphRecoveryOnlyNeedTheLookupOnSnapshotMiss(): void
    {
        $fixture = 'codegen/codegen-post-select-collection-cache-graph-fields';
        $direct = $this->compile($fixture)->dml('updateComment')->direct->targets[0];
        $graph = $this->plan($fixture, 'CommentMap')->update;
        self::assertSame(CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP, $direct->path);
        self::assertSame($direct->path, $graph->evictions[0]->path);
        self::assertSame($direct->maskFields, $graph->evictions[0]->maskFields);
        self::assertSame([], $direct->guardFields);
        self::assertSame([], $graph->evictions[0]->guardFields);
        self::assertSame(GraphArgument::ENTITY, $graph->evictions[0]->recovery->paramSources[0]['sourceParam']);
        self::assertSame('findCommentById', $direct->lookup->source->statementId);
        self::assertSame($graph->evictions[0]->lookup->source->statementId, $direct->lookup->source->statementId);
        self::assertSame(KeySourceKind::RESULT_MAP_OBJECT_READ, $direct->recovery->paramSources[0]['sourceKind']);
        self::assertSame('comment', $direct->recovery->paramSources[0]['sourceParam']);
        self::assertSame('id', $direct->recovery->paramSources[0]['property']);
        self::assertSame(SnapshotAction::MERGE, $graph->partialSnapshot);
    }

    public function testAnOwnerOutsideTheReadMapCanStillHaveAKnownPublicSlot(): void
    {
        $fixture = 'codegen/codegen-post-select-collection-cache-';
        $known = $this->compile($fixture . 'dynamic-lookup');
        $map = $known->objects->results['CommentMap'];
        self::assertNull($known->dml('updateComment')->direct->targets[0]->snapshotFields);
        self::assertSame(PropertyReadKind::Property, $map->paths['postId']->kind);
        self::assertSame(PropertyReadKind::Reflection, $map->paths['postId']->access(typeKnown: false));

        $dynamic = $this->compile($fixture . 'write-map');
        self::assertSame(PropertyReadKind::Reflection, $dynamic->objects->results['CommentMap']->paths['postId']->kind);
    }

    public function testStableOwnerAndDeleteOnlyUseTheRequiredSources(): void
    {
        $plan = $this->compile('codegen/codegen-post-select-collection-cache');
        $update = $plan->dml('updatePost');
        self::assertSame(SnapshotAction::NONE, $update->collectionSnapshot($update->direct->owners[0]));
        $post = $plan->dml('deletePost');
        self::assertSame(SnapshotAction::REMOVE, $post->collectionSnapshot($post->direct->owners[0]));
        $comment = $plan->dml('deleteComment');
        $delete = $comment->direct->targets[0];
        self::assertSame(SnapshotAction::REMOVE, $comment->collectionSnapshot($delete));
        self::assertSame(CrudEmissionPath::DELETE_SNAPSHOT_FALLBACK_LOOKUP, $delete->path);
        self::assertNull($delete->current);
        self::assertSame(['postId' => ['postId', 'post_id']], $delete->snapshotFields);
        $graph = $plan->writes->operations['CommentMap']->delete->evictions[0];
        self::assertSame($delete->snapshotFields, $graph->snapshotFields);
        self::assertSame($delete->lookup->source, $graph->lookup->source);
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
        self::assertSame('findProjectById', $move->lookup->source->statementId);
        self::assertFalse($move->requiresCurrentOwner());

        $insert = $this->compile('codegen/codegen-relation-insert-batch-collection-cache')
            ->dml('insertProjectsBatch')->direct->relations[0];
        self::assertSame(BatchEmissionPath::SINGLE_CURRENT, $insert->path);
        self::assertNull($insert->lookup);
        self::assertFalse($insert->requiresCurrentOwner());
        $delete = $this->compile('codegen/codegen-relation-delete-batch-collection-cache')
            ->dml('deleteProjectsBatch')->direct->relations[0];
        self::assertSame(BatchEmissionPath::SINGLE_LOOKUP, $delete->path);
        self::assertNull($delete->current);
        self::assertFalse($delete->requiresCurrentOwner());
    }

    public function testOnlyManagedPerItemCommandsPrepareKeyColumns(): void
    {
        $independent = $this->compile('codegen/codegen-bulk-upsert')->dml('updateUsersBulk');
        self::assertSame('users', $independent->bulkParam);
        self::assertNull($independent->trackedBulk);
        $oneStatement = $this->compile('codegen/codegen-relation-update-batch-collection-cache')->dml('updateProjectsBatch');
        self::assertNotEmpty($oneStatement->direct->relations);
        self::assertNull($oneStatement->trackedBulk);

        foreach ([null, ...SqlDialect::cases()] as $dialect) {
            $mapping = (new MappingCompiler())->compileFile(__DIR__ . '/../fixtures/xml/examples/cache-writes.xml', dialect: $dialect);
            $bulk = $mapping->dml('moveProjects')->trackedBulk;
            self::assertNotNull($bulk);
            self::assertSame('items', $bulk->parameter);
            self::assertTrue($bulk->needsKeys);
            self::assertSame([$bulk->lookupIds[0][0]], $bulk->bindings['items.id']);
            self::assertSame($bulk->lookupIds[0], $bulk->graphIds['Project']);
            self::assertSame([$bulk->owners[0][0]], $bulk->bindings['items.userId']);
            self::assertNotSame($bulk->lookupIds[0][0], $bulk->owners[0][0]);
            self::assertSame([], $bulk->bindings['items.name']);
        }
    }

    public function testGraphPlansTheLinkArgumentsAndReadsChildrenBeforeReplacingLinks(): void
    {
        $write = $this->plan('codegen/codegen-relation-link-collection-cache', 'UserMap');
        $relations = $write->relations;
        $link = $relations->insertAfter[0];
        [$unlink, $check] = $relations->deleteBefore;
        self::assertSame(CascadeGuard::CheckOwnerKey, $check);
        self::assertSame($link, $relations->updateBefore[1]->operation);
        self::assertSame($unlink, $relations->updateAfter[0]->operation);
        self::assertSame($link, $relations->updateAfter[2]->operation);
        self::assertTrue($link->needsChild);
        self::assertSame([
            'user' => ['child' => false, 'property' => null],
            'project' => ['child' => true, 'property' => null],
        ], $link->arguments);
        self::assertFalse($unlink->needsChild);
        self::assertSame('unlinkUserProjects', $unlink->statementId);
        self::assertCount(2, $relations->deleteBefore);
    }

    public function testGraphPlansTheOwnedBatchSnapshotMaskFromTheChildMap(): void
    {
        $mapping = $this->compile('codegen/codegen-relation-update-batch-collection-cache');
        $write = $mapping->writes->operations['UserMap'];
        self::assertNull($write->update);
        self::assertSame('updateUserGraph', $write->fullUpdateMethod);
        self::assertNull($write->partialUpdateMethod);
        self::assertSame([CascadeGuard::ReadOwnerKey], $write->relations->updateBefore);
        self::assertCount(1, $write->relations->updateAfter);
        $step = $write->relations->updateAfter[0];
        self::assertInstanceOf(OwnedBatchWriteStep::class, $step);
        self::assertSame('executeUpdateProjectsBatchDml', $step->method);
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
        self::assertCount(3, $relations->updateBefore);
        [$read, $step, $check] = $relations->updateBefore;
        self::assertSame(CascadeGuard::ReadOwnerKey, $read);
        self::assertSame(CascadeGuard::CheckOwnerKey, $check);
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
        self::assertSame([CascadeGuard::ReadOwnerKey], $relations->updateBefore);
        self::assertCount(1, $relations->updateAfter);
        $step = $relations->updateAfter[0];
        self::assertSame('updateProjectsBatch', $step->statementId);
        self::assertSame(SnapshotAction::EVICT, $step->snapshot);
        self::assertNull($step->mask);
    }

    public function testGraphCapturesOnlyAGeneratedKeyAndKeepsThePreInsertSnapshot(): void
    {
        $generated = $this->plan('write-graph/write-graph-generated-id', 'UserMap')->insert;
        self::assertSame(SnapshotAction::REPLACE, $generated->snapshot);
        $state = $generated->insertState;
        self::assertSame('id', $state->generatedProperty);
        self::assertSame('id', $state->capture->assignment->property);
        self::assertTrue($state->readIdentityAfter);
        self::assertFalse($state->snapshotAfter);
        self::assertSame([], $state->snapshotPatch);
        self::assertSame(['id'], $state->assignedProperties);

        $manual = $this->plan('write-graph/write-graph-insert-batch', 'UserMap')->insert->insertState;
        self::assertNull($manual->generatedProperty);
        self::assertNull($manual->capture);
        self::assertFalse($manual->readIdentityAfter);
        self::assertFalse($manual->snapshotAfter);
        self::assertSame([], $manual->assignedProperties);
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
            $mapping->mapper->getStatement($step->statementId), new UpdateFieldPlan([], [], [], [], null, null, [], null), $step->method,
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
            self::assertCount(2, $relations->deleteBefore);
            self::assertSame(CascadeGuard::CheckOwnerKey, $relations->deleteBefore[1]);
            self::assertSame([], $relations->deleteAfter);
            $step = $relations->deleteBefore[0];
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
        [$all, $one, $check] = $relations->deleteBefore;
        self::assertSame(CascadeGuard::CheckOwnerKey, $check);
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
        self::assertArrayNotHasKey('projects', $mapping->objects->results['UserMap']->paths);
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
        $relations = $mapping->writes->operations['UserMap']->relations;
        self::assertSame(CascadeGuard::ReadOwnerKey, $relations->updateBefore[0]);
        self::assertSame(CascadeGuard::CheckOwnerKey, $relations->updateBefore[3]);
        self::assertSame(CascadeGuard::CheckOwnerKey, $relations->updateAfter[1]);
        self::assertSame(CascadeGuard::CheckOwnerKey, $relations->updateAfter[4]);
        $updates = array_values(array_filter(
            [...$relations->updateBefore, ...$relations->updateAfter],
            static fn($step) => $step instanceof LinkUpdateStep,
        ));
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
