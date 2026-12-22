<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Infrastructure required by the selected profile after binding interface signatures. */
final readonly class MapperFeatures
{
    /** @var array<string, true> Secondary selects whose rows are also consumed by relation loaders. */
    public array $relationRowSelects;
    /** @var array<string, true> Selects that supply a list even when the interface declares mixed. */
    public array $collectionSelects;
    /** @var array<string, list<ResultMapIr>> Maps contributing relations, including discriminator cases. */
    public array $relationMaps;
    /** @var array<string, true> Selects managing entities in the identity map. */
    public array $trackedSelects;
    /** @var array<string, ResultMapIr> Identity types that explicit SQL mutations may invalidate. */
    public array $lookupWriteTargets;
    /** @var list<string> */
    public array $queryRegions;
    public bool $mappedCache;
    public bool $transactionAccess;
    /** @var array<string, true> Maps that assemble a collection from the owner's rows. */
    private array $joinedCollections;

    /**
     * @param array<string, RelationQuery> $queries
     * @param array<string, Discriminator> $discriminators
     */
    public function __construct(MapperIr $mapper, array $queries, array $discriminators)
    {
        $regions = $secondary = $tracked = $targets = [];
        $cache = $writes = $transactions = false;
        foreach ($mapper->getStatements() as $statement) {
            $region = $statement->select?->resultCacheRegion;
            if ($region !== null) {
                $regions[$region] = $region;
            }
            $transactions = $transactions || $statement->select?->lockMode !== null
                || $statement->insert?->selectKey?->keyProperty !== null || $statement->insert?->assignToParam !== null;
            if ($statement->select === null) {
                $writes = true;
                continue;
            }
            $id = $statement->resultMapId;
            $map = $id === null ? null : $mapper->getResultMap($id);
            if ($map === null || $map->getIdColumns() === []) {
                continue;
            }
            if (!$statement->select->readOnly && !$statement->select->noIdentity && $statement->getReturnType() !== 'void') {
                $tracked[$statement->id] = true;
            }
        }

        $joined = $parents = $relationMaps = [];
        foreach ($mapper->getResultMaps() as $id => $map) {
            if ($map->getIdColumns() !== []) {
                $targets[ltrim($map->getIdentityType(), '\\')] = $map;
            }
            foreach ([$map, ...($discriminators[$id]->targets ?? [])] as $owner) {
                if ($owner->hasRelations()) {
                    $relationMaps[$id][] = $owner;
                    if ($owner !== $map) {
                        $parents[$owner->getId()][] = $id;
                    }
                }
            }
            $cache = $cache || $map->hasCache();
            $transactions = $transactions || $map->getInsertId() !== null || $map->getUpdateId() !== null
                || $map->getDeleteId() !== null;
            foreach ($map->getCollections() as $relation) {
                if ($relation->getJoinedResultMapId() !== null) {
                    $joined[$id] = true;
                }
                $cache = $cache || $relation->hasCache();
                $transactions = $transactions || $relation->getUpdateBatchId() !== null
                    || $relation->getDeleteBatchId() !== null || $relation->getOrphanRemovalByOwnerId() !== null;
            }
            foreach ($map->getAssociations() as $association) {
                if (($target = $association->getJoinedResultMapId()) !== null) {
                    $parents[$target][] = $id;
                }
            }
        }
        // Propagate through inline associations once, including shared subgraphs and cycles before validation.
        $pending = array_keys($joined);
        while ($pending !== []) {
            $target = array_pop($pending);
            foreach ($parents[$target] ?? [] as $parent) {
                if (!isset($joined[$parent])) {
                    $joined[$parent] = true;
                    $pending[] = $parent;
                }
            }
        }
        $this->joinedCollections = $joined;
        $this->relationMaps = $relationMaps;
        $collections = [];
        foreach ($queries as $query) {
            if ($query->relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $collections[$query->select->id] = true;
            }
            if ($query->batchSelect !== null) {
                $collections[$query->batchSelect->id] = true;
            }
            if ($query->batchSelect !== null || $query->cacheId !== null) {
                $secondary[($query->batchSelect ?? $query->select)->id] = true;
            }
        }
        sort($regions, SORT_STRING);
        $this->relationRowSelects = $secondary;
        $this->collectionSelects = $collections;
        $this->trackedSelects = $tracked;
        $this->lookupWriteTargets = $writes ? $targets : [];
        $this->queryRegions = $regions;
        $this->mappedCache = $cache;
        $this->transactionAccess = $transactions || $cache || $tracked !== [] || $this->lookupWriteTargets !== [];
    }

    public function canPage(string $resultMapId): bool
    {
        return !isset($this->joinedCollections[$resultMapId]);
    }
}
