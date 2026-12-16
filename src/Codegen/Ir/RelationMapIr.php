<?php
declare(strict_types=1);

namespace Archetype\Codegen\Ir;

final class RelationMapIr
{
    public const string KIND_ASSOCIATION = 'association';
    public const string KIND_COLLECTION = 'collection';
    public const string CACHE_USAGE_READ_ONLY = ResultMapIr::CACHE_USAGE_READ_ONLY;
    public const string CACHE_USAGE_NONSTRICT_READ_WRITE = ResultMapIr::CACHE_USAGE_NONSTRICT_READ_WRITE;
    public const string CACHE_USAGE_READ_WRITE = ResultMapIr::CACHE_USAGE_READ_WRITE;
    public const string OWNERSHIP_OWNED = 'owned';
    public const string OWNERSHIP_REFERENCE = 'reference';
    public const string OWNERSHIP_LINK = 'link';
    public const string DELETE_MODE_CASCADE = 'cascade';
    public const string DELETE_MODE_DETACH = 'detach';
    public const string INSERT_ORDER_AFTER = 'after';
    public const string INSERT_ORDER_BEFORE = 'before';

    /** @param array<string, string>|null $selectParamMap */
    public function __construct(
        private readonly string $kind,
        private readonly string $property,
        private readonly ?string $resultMapId,
        private readonly ?string $columnPrefix,
        private readonly ?string $selectId,
        private readonly ?string $selectColumn,
        private readonly ?array $selectParamMap,
        private readonly bool $selectBatch,
        private readonly ?string $selectBatchId,
        private readonly ?string $batchParam,
        private readonly ?string $collectionClass,
        private readonly ?string $backref,
        private readonly bool $lazy,
        private readonly string $ownership = self::OWNERSHIP_REFERENCE,
        private readonly string $deleteMode = self::DELETE_MODE_CASCADE,
        private readonly ?string $detachId = null,
        private readonly ?string $detachBatchId = null,
        private readonly ?string $detachBatchParam = null,
        private readonly ?string $linkId = null,
        private readonly ?string $unlinkId = null,
        private readonly ?string $unlinkByOwnerId = null,
        private readonly bool $orphanRemoval = false,
        private readonly ?string $orphanRemovalByOwnerId = null,
        private readonly string $insertOrder = self::INSERT_ORDER_AFTER,
        private readonly ?string $insertBatchId = null,
        private readonly ?string $insertBatchParam = null,
        private readonly ?string $deleteBatchId = null,
        private readonly ?string $deleteBatchParam = null,
        private readonly ?string $updateBatchId = null,
        private readonly ?string $updateBatchParam = null,
        private readonly ?int $batchChunk = null,
        private readonly ?string $cacheUsage = null,
        private readonly ?string $cacheRegion = null
    ) {}

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getProperty(): string
    {
        return $this->property;
    }

    public function getResultMapId(): ?string
    {
        return $this->resultMapId;
    }

    public function getColumnPrefix(): ?string
    {
        return $this->columnPrefix;
    }

    public function getSelectId(): ?string
    {
        return $this->selectId;
    }

    public function getSelectColumn(): ?string
    {
        return $this->selectColumn;
    }

    /**
     * @return array<string, string>|null
     */
    public function getSelectParamMap(): ?array
    {
        return $this->selectParamMap;
    }

    /** @return array<string, string> SQL columns in the argument order of the single-owner select. */
    public function selectColumns(StatementIr $select): array
    {
        $order = $select->getParamOrder();
        if ($this->selectParamMap === null) {
            if ($this->selectColumn === null || count($order) !== 1) {
                throw new \LogicException("Relation '{$this->property}' requires one select argument");
            }
            return [$order[0] => $this->selectColumn];
        }
        $columns = [];
        foreach ($order as $param) {
            if (isset($this->selectParamMap[$param])) {
                $columns[$param] = $this->selectParamMap[$param];
            }
        }
        return $columns;
    }

    public function isSelectBatch(): bool
    {
        return $this->selectBatch;
    }

    public function getSelectBatchId(): ?string
    {
        return $this->selectBatchId;
    }

    public function getBatchParam(): ?string
    {
        return $this->batchParam;
    }

    public function getCollectionClass(): ?string
    {
        return $this->collectionClass;
    }

    public function getBackref(): ?string
    {
        return $this->backref;
    }

    public function isLazy(): bool
    {
        return $this->lazy;
    }

    public function getOwnership(): string
    {
        return $this->ownership;
    }

    public function getDeleteMode(): string
    {
        return $this->deleteMode;
    }

    public function getDetachId(): ?string
    {
        return $this->detachId;
    }

    public function getDetachBatchId(): ?string
    {
        return $this->detachBatchId;
    }

    public function getDetachBatchParam(): ?string
    {
        return $this->detachBatchParam;
    }

    public function getLinkId(): ?string
    {
        return $this->linkId;
    }

    public function getUnlinkId(): ?string
    {
        return $this->unlinkId;
    }

    public function getUnlinkByOwnerId(): ?string
    {
        return $this->unlinkByOwnerId;
    }

    public function isOrphanRemoval(): bool
    {
        return $this->orphanRemoval;
    }

    public function getOrphanRemovalByOwnerId(): ?string
    {
        return $this->orphanRemovalByOwnerId;
    }

    public function getInsertOrder(): string
    {
        return $this->insertOrder;
    }

    public function getInsertBatchId(): ?string
    {
        return $this->insertBatchId;
    }

    public function getInsertBatchParam(): ?string
    {
        return $this->insertBatchParam;
    }

    public function getDeleteBatchId(): ?string
    {
        return $this->deleteBatchId;
    }

    public function getDeleteBatchParam(): ?string
    {
        return $this->deleteBatchParam;
    }

    public function getUpdateBatchId(): ?string
    {
        return $this->updateBatchId;
    }

    public function getUpdateBatchParam(): ?string
    {
        return $this->updateBatchParam;
    }

    public function getBatchChunk(): ?int
    {
        return $this->batchChunk;
    }

    public function relationId(string $ownerType): string
    {
        return ltrim($ownerType, '\\') . '::' . $this->property;
    }

    public function hasCache(): bool
    {
        return $this->cacheUsage !== null;
    }

    public function getCacheUsage(): ?string
    {
        return $this->cacheUsage;
    }

    public function getCacheRegion(): ?string
    {
        return $this->cacheRegion;
    }
}
