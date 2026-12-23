<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Graph operations enabled by the selected statements and their linked method signatures. */
final readonly class WriteGraph
{
    public bool $enabled;
    public bool $invalidatesLookups;
    /** @var array<string, string> Statement ID to private method used by graph writes. */
    public array $dmlHelpers;
    /** @var array<string, list<ResultMapIr>> Keyed maps whose insert can resolve a conflict. */
    public array $upsertTargets;
    /** @var array<string, array<string, ResultMapIr>> Keyed children by batch statement and result map ID. */
    public array $batchTargets;
    /** @var array<string, true> Result maps whose updates include relation writes. */
    public array $relationUpdates;
    /** @var array<string, true> Result maps that can run relation writes for a partial update. */
    public array $partialRelationUpdates;
    /** @var array<string, list<RelationMapIr>> */
    public array $orphanItems;
    /** @var array<string, list<RelationMapIr>> */
    public array $orphanOwners;

    /** @var array<string, array<string, list<RelationMapIr>>> Ordered operations per owner map. */
    public array $owned;
    /** @var array<string, array<string, list<ResultMapIr>>> Write targets by owner map and property. */
    private array $targets;

    /**
     * @param array<string, ResultMapIr> $lookupWriteTargets
     * @param array<string, Discriminator> $discriminators
     */
    public function __construct(MapperIr $mapper, public array $lookupWriteTargets, array $discriminators)
    {
        $writes = false;
        $this->invalidatesLookups = $lookupWriteTargets !== [];
        $this->dmlHelpers = $this->invalidatesLookups ? self::dmlHelpers($mapper) : [];
        [$this->targets, $updates] = self::analyseRelations($mapper, $discriminators);
        $partial = $items = $owners = $owned = $upserts = $batches = [];
        foreach ($mapper->getResultMaps() as $id => $map) {
            $inserts = $map->getInsertIds();
            $statements = $map->getUpdateIds();
            if ($inserts !== [] || $statements !== [] || $map->getDeleteIds() !== []) {
                $writes = true;
            }
            foreach ($inserts as $insert) {
                if ($mapper->getStatement($insert)?->insert?->upsert !== null && $map->getIdColumns() !== []) {
                    $upserts[$insert][] = $map;
                }
            }
            if (isset($updates[$id]) && $statements !== [] && array_all(
                $statements,
                static fn(string $name): bool => in_array('fields', $mapper->getStatement($name)?->getParamOrder() ?? [], true)
            )) {
                $partial[$id] = true;
            }

            $steps = [
                'insert_before' => [], 'insert_after' => [],
                'update_before' => [], 'update_after' => [],
                'delete_before' => [], 'delete_after' => [], 'detach' => [],
            ];
            foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $targets = $this->targets($map, $relation);
                foreach ([
                    $relation->getInsertBatchId(), $relation->getUpdateBatchId(),
                    $relation->getDeleteBatchId(), $relation->getDetachBatchId(),
                ] as $batch) {
                    if ($batch !== null && isset($targets[0]) && $targets[0]->getIdProperties() !== []) {
                        $batches[$batch][$targets[0]->getId()] = $targets[0];
                    }
                }
                $before = $relation->getInsertOrder() === RelationMapIr::INSERT_ORDER_BEFORE;
                if ($relation->getInsertBatchId() !== null || array_any($targets, static fn(ResultMapIr $t): bool => $t->getInsertIds() !== [])) {
                    $steps[$before ? 'insert_before' : 'insert_after'][] = $relation;
                }
                if ($relation->getUpdateBatchId() !== null || array_any(
                    $targets, static fn(ResultMapIr $t): bool => $t->getUpdateIds() !== [] || isset($updates[$t->getId()])
                )) {
                    $steps[$before ? 'update_before' : 'update_after'][] = $relation;
                }
                $deletes = $relation->getDeleteBatchId() !== null
                    || array_any($targets, static fn(ResultMapIr $t): bool => $t->getDeleteIds() !== []);
                if ($relation->getDeleteMode() === RelationMapIr::DELETE_MODE_DETACH) {
                    $steps['detach'][] = $relation;
                } elseif ($deletes) {
                    $steps[$before ? 'delete_after' : 'delete_before'][] = $relation;
                }
                if ($relation->isOrphanRemoval()) {
                    if ($relation->getOrphanRemovalByOwnerId() !== null) {
                        $owners[$id][] = $relation;
                    }
                    if ($deletes) {
                        $items[$id][] = $relation;
                    }
                }
            }
            $owned[$id] = $steps;
        }
        $this->enabled = $writes || $updates !== [] || $items !== [] || $owners !== [];
        $this->upsertTargets = $upserts;
        $this->batchTargets = $batches;
        $this->relationUpdates = $updates;
        $this->partialRelationUpdates = $partial;
        $this->orphanItems = $items;
        $this->orphanOwners = $owners;
        $this->owned = $owned;
    }

    /** Optimistic writes require the raw row count from DataAccess. */
    public static function usesMapper(ResultMapIr $map, StatementIr $statement): bool
    {
        return $statement->kind === StatementIr::KIND_INSERT
            || ($map->getDiscriminatorRootId() !== null && !$statement->update?->optimisticLock);
    }

    public function dmlMethod(string $id): string
    {
        return $this->dmlHelpers[$id] ?? $id;
    }

    /** @return list<ResultMapIr> Declared map followed by the accepted discriminator cases. */
    public function targets(ResultMapIr $owner, RelationMapIr $relation): array
    {
        return $this->targets[$owner->getId()][$relation->getProperty()] ?? [];
    }

    /** @return array<string, string> Direct statements clear all lookup targets. Graph writes handle their own IDs. */
    private static function dmlHelpers(MapperIr $mapper): array
    {
        $methods = [];
        foreach ($mapper->getResultMaps() as $map) {
            $ids = [];
            foreach ([...$map->getInsertIds(), ...$map->getUpdateIds(), ...$map->getDeleteIds()] as $id) {
                $statement = $mapper->getStatement($id);
                if ($statement !== null && self::usesMapper($map, $statement)) {
                    $ids[] = $id;
                }
            }
            $deletes = $map->getDeleteIds() !== [];
            foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
                if ($map->getInsertIds() !== []) {
                    $ids[] = $relation->getInsertBatchId();
                }
                $ids[] = $relation->getUpdateBatchId();
                $ids[] = $relation->getLinkId();
                $ids[] = $relation->getUnlinkByOwnerId();
                $ids[] = $relation->getOrphanRemovalByOwnerId();
                if ($deletes || $relation->isOrphanRemoval()) {
                    $ids[] = $relation->getDeleteBatchId();
                }
                if ($deletes) {
                    $ids[] = $relation->getDetachBatchId() ?? $relation->getDetachId();
                    if ($relation->getUnlinkByOwnerId() === null) {
                        $ids[] = $relation->getUnlinkId();
                    }
                }
            }
            foreach ($ids as $id) {
                // UPSERT has the same invalidation plan for a graph and for a direct call.
                if ($id !== null && $mapper->getStatement($id)?->insert?->upsert === null) {
                    $methods[$id] = 'execute' . ucfirst($id) . 'Dml';
                }
            }
        }
        return $methods;
    }

    /**
     * Resolve each writable relation once and propagate updates independently of declaration order.
     *
     * @param array<string, Discriminator> $discriminators
     * @return array{array<string, array<string, list<ResultMapIr>>>, array<string, true>}
     */
    private static function analyseRelations(MapperIr $mapper, array $discriminators): array
    {
        $targets = $parents = $pending = $updates = [];
        foreach ($mapper->getResultMaps() as $id => $map) {
            foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
                $ownership = $relation->getOwnership();
                if ($ownership === RelationMapIr::OWNERSHIP_REFERENCE) {
                    continue;
                }
                $target = $mapper->relationTarget($relation);
                $maps = [];
                if ($target !== null) {
                    $discriminator = $discriminators[$target->getId()] ?? null;
                    $maps = $discriminator?->maps() ?? [$target];
                }
                $targets[$id][$relation->getProperty()] = $maps;
                if ($ownership === RelationMapIr::OWNERSHIP_LINK || $relation->getUpdateBatchId() !== null) {
                    $updates[$id] = true;
                } else {
                    foreach ($maps as $target) {
                        $parents[$target->getId()][] = $id;
                    }
                }
            }
            if (isset($updates[$id]) || $map->getUpdateIds() !== []) {
                $pending[] = $id;
            }
        }
        while ($pending !== []) {
            $target = array_pop($pending);
            foreach ($parents[$target] ?? [] as $id) {
                if (!isset($updates[$id])) {
                    $updates[$id] = true;
                    $pending[] = $id;
                }
            }
        }
        return [$targets, $updates];
    }
}
