<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;

/** @internal Infrastructure required by the selected profile after binding interface signatures. */
final readonly class MapperFeatures
{
    /** @var array<string, true> Secondary selects whose rows are also consumed by relation loaders. */
    public array $relationRowSelects;
    /** @var array<string, true> Selects managing entities in the identity map. */
    public array $trackedSelects;
    /** @var array<string, ResultMapIr> Identity types that explicit SQL mutations may invalidate. */
    public array $lookupWriteTargets;
    /** @var list<string> */
    public array $queryRegions;
    public bool $mappedCache;
    public bool $transactionAccess;

    /** @param array<string, RelationQuery> $queries */
    public function __construct(MapperIr $mapper, array $queries)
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
            if ($statement->primaryKeyBindings !== []) {
                $targets[$map->getIdentityType()] = $map;
            }
        }

        foreach ($mapper->getResultMaps() as $map) {
            $cache = $cache || $map->hasCache();
            $transactions = $transactions || $map->getInsertId() !== null || $map->getUpdateId() !== null
                || $map->getDeleteId() !== null;
            foreach ($map->getCollections() as $relation) {
                $cache = $cache || $relation->hasCache();
                $transactions = $transactions || $relation->getUpdateBatchId() !== null
                    || $relation->getDeleteBatchId() !== null || $relation->getOrphanRemovalByOwnerId() !== null;
            }
        }
        foreach ($queries as $query) {
            if ($query->batchSelect !== null || $query->cacheId !== null) {
                $secondary[($query->batchSelect ?? $query->select)->id] = true;
            }
        }
        sort($regions, SORT_STRING);
        $this->relationRowSelects = $secondary;
        $this->trackedSelects = $tracked;
        $this->lookupWriteTargets = $writes ? $targets : [];
        $this->queryRegions = $regions;
        $this->mappedCache = $cache;
        $this->transactionAccess = $transactions || $cache || $tracked !== [] || $this->lookupWriteTargets !== [];
    }
}
