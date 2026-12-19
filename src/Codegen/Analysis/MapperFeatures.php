<?php
declare(strict_types=1);

namespace Archetype\Codegen\Analysis;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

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

    public function __construct(MapperIr $mapper)
    {
        $regions = $secondary = $tracked = $targets = [];
        $cache = $writes = $transactions = false;
        foreach ($mapper->getStatements() as $statement) {
            $region = $statement->getResultCacheRegion();
            if ($region !== null) {
                $regions[$region] = $region;
            }
            // keyProperty requires rollback even before its recipient parameter is resolved.
            $transactions = $transactions || $statement->getLockMode() !== null
                || $statement->getSelectKey()?->getKeyProperty() !== null || $statement->getAssignToParam() !== null;
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                $writes = true;
                continue;
            }
            $id = $statement->getResultMapId();
            $map = $id === null ? null : $mapper->getResultMap($id);
            if ($map === null || $map->getIdColumns() === []) {
                continue;
            }
            if (!$statement->isReadOnly() && !$statement->isNoIdentity() && $statement->getReturnType() !== 'void') {
                $tracked[$statement->getId()] = true;
            }
            if ($statement->getPrimaryKeyBindings() !== []) {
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
            foreach ([...$map->getAssociations(), ...$map->getCollections()] as $relation) {
                $id = $relation->getSelectId();
                if ($id !== null && ($relation->isSelectBatch() || $relation->hasCache())) {
                    $secondary[$relation->getSelectBatchId() ?? $id] = true;
                }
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
