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
    /** @var array<string, array<string, int>> Select ID to counters for reachable recursive declarations. */
    public array $depthSelects;
    /** @var array<string, true> Selects that supply a list even when the interface declares mixed. */
    public array $collectionSelects;
    /** @var array<string, list<ResultMapIr>> Maps contributing relations, including discriminator cases. */
    public array $relationMaps;
    /** @var array<string, true> Selects managing entities in the identity map. */
    public array $trackedSelects;
    /** @var array<string, list<string>> Tracked SELECTs by result map, independent of lookup. */
    public array $trackedSelectsByMap;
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
        $regions = $secondary = $tracked = $reads = $targets = [];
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
                $reads[$map->getId()][] = $statement->id;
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
        $this->joinedCollections = self::includeParents($joined, $parents);
        $this->relationMaps = $relationMaps;
        $collections = $bounded = [];
        foreach ($queries as $key => $query) {
            if ($query->relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $collections[$query->select->id] = true;
            }
            if ($query->batchSelect !== null) {
                $collections[$query->batchSelect->id] = true;
            }
            if ($query->batchSelect !== null || $query->cacheId !== null) {
                $secondary[$query->source->id] = true;
            }
            if ($query->relation->getMaxDepth() !== null && $query->eagerMapId !== null) {
                $bounded[$query->parent->getId()][$key] = $query->eagerMapId;
            }
        }
        sort($regions, SORT_STRING);
        $this->relationRowSelects = $secondary;
        $this->depthSelects = $bounded === [] ? [] : self::depthSelects($mapper, $queries, $joined, $parents, $bounded);
        $this->collectionSelects = $collections;
        $this->trackedSelects = $tracked;
        $this->trackedSelectsByMap = $reads;
        $this->lookupWriteTargets = $writes ? $targets : [];
        $this->queryRegions = $regions;
        $this->mappedCache = $cache;
        $this->transactionAccess = $transactions || $cache || $tracked !== [] || $this->lookupWriteTargets !== [];
    }

    /**
     * @param array<string, RelationQuery> $queries
     * @param array<string, true> $joined Maps that join a collection.
     * @param array<string, list<string>> $parents Joined associations and discriminator cases.
     * @param array<string, array<string, string>> $bounded Owner to bounded relation keys and their target IDs.
     * @return array<string, array<string, int>>
     */
    private static function depthSelects(
        MapperIr $mapper, array $queries, array $joined, array $parents, array $bounded,
    ): array {
        // Unlike pagination, depth also crosses joined collections and nested eager selects.
        foreach ($joined as $id => $_) {
            foreach ($mapper->getResultMap($id)->getCollections() as $relation) {
                if (($target = $relation->getJoinedResultMapId()) !== null) {
                    $parents[$target][] = $id;
                }
            }
        }
        foreach ($queries as $query) {
            if ($query->eagerMapId !== null) {
                $parents[$query->eagerMapId][] = $query->parent->getId();
            }
        }
        $counters = [];
        $index = 0;
        foreach ($bounded as $owner => $targets) {
            $ancestors = self::includeParents([$owner => true], $parents);
            foreach ($targets as $key => $target) {
                // If its rows cannot reach this owner, the declaration cannot repeat on a path.
                if (!isset($ancestors[$target])) {
                    continue;
                }
                ++$index;
                foreach ($ancestors as $id => $_) {
                    $counters[$id][$key] = $index;
                }
            }
        }
        $depth = [];
        // Only methods called as secondary reads need to accept counters from a caller.
        foreach ($queries as $query) {
            if ($query->eagerMapId !== null && isset($counters[$query->eagerMapId])) {
                $depth[$query->source->id] = $counters[$query->eagerMapId];
            }
        }
        return $depth;
    }

    /**
     * @param array<string, true> $maps
     * @param array<string, list<string>> $parents
     * @return array<string, true>
     */
    private static function includeParents(array $maps, array $parents): array
    {
        if ($maps === [] || $parents === []) {
            return $maps;
        }
        $pending = array_keys($maps);
        while ($pending !== []) {
            $target = array_pop($pending);
            foreach ($parents[$target] ?? [] as $parent) {
                if (!isset($maps[$parent])) {
                    $maps[$parent] = true;
                    $pending[] = $parent;
                }
            }
        }
        return $maps;
    }

    public function canPage(string $resultMapId): bool
    {
        return !isset($this->joinedCollections[$resultMapId]);
    }
}
