<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\MappingException;
use Archetype\Util\Identifier;
use DOMElement;

/** @internal Parse one relation. Cross-references are checked after all maps are known. */
final readonly class RelationMapParser
{
    use MapperParserHelpers;

    public function __construct(private ?string $fetchProfile = null) {}

    public function parse(DOMElement $node, string $kind, ResultMapIr $ownerMap): ?RelationMapIr
    {
        $this->assertLeaf($node, [
            'property',
            'resultMap',
            'columnPrefix',
            'select',
            'column',
            'batch',
            'selectBatchId',
            'batchParam',
            'batchChunk',
            'batchPositionColumn',
            'keyComparison',
            'insertBatch',
            'insertBatchParam',
            'deleteBatch',
            'deleteBatchParam',
            'updateBatch',
            'updateBatchParam',
            'collectionClass',
            'backref',
            'lazy',
            'maxDepth',
            'fetchProfile',
            'ownership',
            'deleteMode',
            'detach',
            'detachBatch',
            'detachBatchParam',
            'link',
            'unlink',
            'unlinkByOwner',
            'orphanRemoval',
            'orphanRemovalByOwner',
            'insertOrder',
            'cacheUsage',
            'cacheRegion',
        ]);
        $property = $this->requireAttribute($node, 'property');
        if (!$this->matchesFetchProfile($this->readOptionalNonEmptyAttribute($node, 'fetchProfile'))) {
            return null;
        }

        $rawCacheUsage = $this->readOptionalNonEmptyAttribute($node, 'cacheUsage');
        $cacheUsage = $this->normalizeResultMapCacheUsage(
            $rawCacheUsage,
            "relation '{$ownerMap->getId()}.{$property}'"
        );
        $cacheRegion = $this->readOptionalNonEmptyAttribute($node, 'cacheRegion');
        $resultMap = $this->readOptionalAttribute($node, 'resultMap');
        $selectId = $this->readOptionalAttribute($node, 'select');
        $columnPrefix = $this->readOptionalAttribute($node, 'columnPrefix');
        $column = $this->readOptionalAttribute($node, 'column');
        $selectBatchId = $this->readOptionalNonEmptyAttribute($node, 'selectBatchId');
        $batchParam = $this->readOptionalNonEmptyAttribute($node, 'batchParam');
        $position = $this->readOptionalNonEmptyAttribute($node, 'batchPositionColumn');
        $comparison = $this->readOptionalNonEmptyAttribute($node, 'keyComparison');
        $batchChunk = $this->parsePositiveIntAttribute($node, 'batchChunk');
        $insertBatchId = $this->readOptionalNonEmptyAttribute($node, 'insertBatch');
        $insertBatchParam = $this->readOptionalNonEmptyAttribute($node, 'insertBatchParam');
        $deleteBatchId = $this->readOptionalNonEmptyAttribute($node, 'deleteBatch');
        $deleteBatchParam = $this->readOptionalNonEmptyAttribute($node, 'deleteBatchParam');
        $updateBatchId = $this->readOptionalNonEmptyAttribute($node, 'updateBatch');
        $updateBatchParam = $this->readOptionalNonEmptyAttribute($node, 'updateBatchParam');
        $collectionClass = $this->readOptionalNonEmptyAttribute($node, 'collectionClass');
        $backref = $this->readOptionalNonEmptyAttribute($node, 'backref');
        $lazy = $this->readOptionalBoolAttribute($node, 'lazy') ?? false;
        $ownership = $this->readOptionalNonEmptyAttribute($node, 'ownership')
            ?? RelationMapIr::OWNERSHIP_REFERENCE;
        $deleteMode = $this->readOptionalNonEmptyAttribute($node, 'deleteMode')
            ?? RelationMapIr::DELETE_MODE_CASCADE;
        $detachId = $this->readOptionalNonEmptyAttribute($node, 'detach');
        $detachBatchId = $this->readOptionalNonEmptyAttribute($node, 'detachBatch');
        $detachBatchParam = $this->readOptionalNonEmptyAttribute($node, 'detachBatchParam');
        $linkId = $this->readOptionalNonEmptyAttribute($node, 'link');
        $unlinkId = $this->readOptionalNonEmptyAttribute($node, 'unlink');
        $unlinkByOwnerId = $this->readOptionalNonEmptyAttribute($node, 'unlinkByOwner');
        $orphanRemoval = $this->readOptionalBoolAttribute($node, 'orphanRemoval') ?? false;
        $orphanRemovalByOwnerId = $this->readOptionalNonEmptyAttribute($node, 'orphanRemovalByOwner');
        $insertOrder = $this->readOptionalNonEmptyAttribute($node, 'insertOrder')
            ?? RelationMapIr::INSERT_ORDER_AFTER;
        foreach ([
            'batchParam' => $batchParam,
            'batchPositionColumn' => $position,
            'insertBatchParam' => $insertBatchParam,
            'deleteBatchParam' => $deleteBatchParam,
            'updateBatchParam' => $updateBatchParam,
            'detachBatchParam' => $detachBatchParam,
            'backref' => $backref,
        ] as $name => $value) {
            if ($value !== null && !Identifier::isValid($value)) {
                throw new MappingException("Invalid {$name} name: {$value}");
            }
        }
        if ($collectionClass !== null) {
            $this->assertValidPhpClassName($collectionClass, "relation '{$property}'", 'collectionClass');
        }
        $selectParamMap = null;
        if ($column !== null && $this->looksLikeColumnMap($column)) {
            $selectParamMap = $this->parseColumnMap($column, $node, $ownerMap->getId(), $property);
            $column = null;
        }
        $selectBatch = $this->readOptionalBoolAttribute($node, 'batch') ?? false;

        if ($this->isNestedProperty($property)) {
            throw new MappingException("Nested property paths are not allowed: {$property}");
        }
        if (!Identifier::isValid($property)) {
            throw new MappingException("Invalid relation property '{$property}'");
        }
        if ($cacheRegion !== null && $cacheUsage === null) {
            throw new MappingException("cacheRegion requires cacheUsage in relation '{$ownerMap->getId()}.{$property}'");
        }
        if ($cacheUsage !== null && $cacheRegion === null) {
            $cacheRegion = $ownerMap->getType() . '.' . $property;
        }

        if ($position !== null || $comparison !== null) {
            if ($kind !== RelationMapIr::KIND_COLLECTION || $selectId === null) {
                throw new MappingException('batchPositionColumn and keyComparison require a collection with select');
            }
            if ($comparison !== null && $comparison !== 'exactInteger') {
                throw new MappingException('keyComparison must be exactInteger');
            }
            if ($position !== null && (!$selectBatch || $comparison !== null)) {
                throw new MappingException('batchPositionColumn requires batch="true" and excludes keyComparison');
            }
        }
        $relation = new RelationMapIr(
            kind: $kind,
            property: $property,
            resultMapId: $resultMap,
            columnPrefix: $columnPrefix,
            selectId: $selectId,
            selectColumn: $column,
            selectParamMap: $selectParamMap,
            selectBatch: $selectBatch,
            selectBatchId: $selectBatchId,
            batchParam: $batchParam,
            collectionClass: $collectionClass,
            backref: $backref,
            lazy: $lazy,
            maxDepth: $this->parsePositiveIntAttribute($node, 'maxDepth'),
            ownership: $ownership,
            deleteMode: $deleteMode,
            detachId: $detachId,
            detachBatchId: $detachBatchId,
            detachBatchParam: $detachBatchParam,
            linkId: $linkId,
            unlinkId: $unlinkId,
            unlinkByOwnerId: $unlinkByOwnerId,
            orphanRemoval: $orphanRemoval,
            orphanRemovalByOwnerId: $orphanRemovalByOwnerId,
            insertOrder: $insertOrder,
            insertBatchId: $insertBatchId,
            insertBatchParam: $insertBatchParam,
            deleteBatchId: $deleteBatchId,
            deleteBatchParam: $deleteBatchParam,
            updateBatchId: $updateBatchId,
            updateBatchParam: $updateBatchParam,
            batchChunk: $batchChunk,
            batchPositionColumn: $position,
            exactInteger: $comparison !== null,
            cacheUsage: $cacheUsage,
            cacheRegion: $cacheRegion
        );
        $this->validateLoading($node, $relation);
        $this->validateOwnership($node, $relation);
        $this->validateColumns($relation);
        return $relation;
    }

    private function matchesFetchProfile(?string $raw): bool
    {
        if ($raw === null) {
            return true;
        }
        $profiles = array_filter(array_map('trim', explode(',', $raw)), static fn(string $part): bool => $part !== '');
        if ($profiles === []) {
            throw new MappingException("Invalid fetchProfile value: {$raw}");
        }
        foreach ($profiles as $profile) {
            if (!Identifier::isValid($profile)) {
                throw new MappingException("Invalid fetchProfile value: {$profile}");
            }
        }
        return in_array($this->fetchProfile, $profiles, true);
    }

    private function validateLoading(DOMElement $node, RelationMapIr $relation): void
    {
        $selectId = $relation->getSelectId();
        $selectBatch = $relation->isSelectBatch();
        $selectBatchId = $relation->getSelectBatchId();
        $kind = $relation->getKind();
        if ($relation->getResultMapId() === null && $selectId === null) {
            throw new MappingException('association/collection requires resultMap or select');
        }
        if ($node->hasAttribute('batch') && $selectId === null) {
            throw new MappingException('batch is only allowed for association/collection with select');
        }
        if ($selectBatchId !== null && $selectId === null) {
            throw new MappingException('selectBatchId is only allowed for association/collection with select');
        }
        if ($selectBatchId !== null && !$selectBatch) {
            throw new MappingException('selectBatchId is only allowed when batch="true"');
        }
        if ($relation->getBatchParam() !== null && !$selectBatch) {
            throw new MappingException('batchParam is only allowed when batch="true"');
        }
        foreach (['insertBatch', 'deleteBatch', 'updateBatch', 'detachBatch'] as $operation) {
            if ($node->hasAttribute($operation . 'Param') && !$node->hasAttribute($operation)) {
                throw new MappingException("{$operation}Param is only allowed when {$operation} is set");
            }
        }
        if ($relation->getSelectParamMap() !== null && $selectId === null) {
            throw new MappingException('column mapping is only allowed for association/collection with select');
        }
        if ($relation->isLazy() && $selectId === null) {
            throw new MappingException('lazy is only allowed for association/collection with select');
        }
        if ($relation->getMaxDepth() !== null && ($selectId === null || $relation->isLazy())) {
            throw $this->elementError($node, 'maxDepth requires an eager relation with select');
        }
        if ($relation->getCollectionClass() !== null && $kind !== RelationMapIr::KIND_COLLECTION) {
            throw new MappingException('collectionClass is only allowed for <collection>');
        }
        if ($relation->isLazy() && $kind === RelationMapIr::KIND_COLLECTION && $relation->getCollectionClass() === null) {
            throw new MappingException('lazy collection requires collectionClass');
        }
    }

    private function validateOwnership(DOMElement $node, RelationMapIr $relation): void
    {
        $property = $relation->getProperty();
        $ownership = $relation->getOwnership();
        $kind = $relation->getKind();
        $deleteMode = $relation->getDeleteMode();
        $this->assertOwnership($ownership, "relation '{$property}'");
        if ($ownership === RelationMapIr::OWNERSHIP_OWNED) {
            if ($node->hasAttribute('deleteMode')) {
                $this->assertDeleteMode($deleteMode, "relation '{$property}'");
            }
            if ($node->hasAttribute('detach') && $deleteMode !== RelationMapIr::DELETE_MODE_DETACH) {
                throw new MappingException('detach is only allowed for deleteMode="detach"');
            }
            if ($node->hasAttribute('detachBatch') && $deleteMode !== RelationMapIr::DELETE_MODE_DETACH) {
                throw new MappingException('detachBatch is only allowed for deleteMode="detach"');
            }
            if ($node->hasAttribute('deleteBatch') && $deleteMode === RelationMapIr::DELETE_MODE_DETACH) {
                throw new MappingException('deleteBatch is not allowed for deleteMode="detach"');
            }
            if ($node->hasAttribute('orphanRemoval') && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MappingException('orphanRemoval is only allowed for <collection>');
            }
            if ($node->hasAttribute('orphanRemovalByOwner') && $kind !== RelationMapIr::KIND_COLLECTION) {
                throw new MappingException('orphanRemovalByOwner is only allowed for <collection>');
            }
            if ($node->hasAttribute('insertOrder')) {
                $this->assertInsertOrder($relation->getInsertOrder(), "relation '{$property}'");
            }
            if ($kind !== RelationMapIr::KIND_COLLECTION) {
                foreach (['insertBatch', 'deleteBatch', 'updateBatch', 'detachBatch'] as $operation) {
                    if ($node->hasAttribute($operation)) {
                        throw new MappingException("{$operation} is only allowed for <collection>");
                    }
                }
                if ($relation->getBatchChunk() !== null && !$relation->isSelectBatch()) {
                    throw new MappingException('batchChunk is only allowed for <collection>');
                }
            }
        } else {
            $this->rejectOwnedOptions($node, $relation);
        }
        if ($ownership === RelationMapIr::OWNERSHIP_LINK) {
            if ($relation->getLinkId() === null) {
                throw new MappingException('link is required for ownership="link"');
            }
        } else {
            foreach (['link', 'unlink', 'unlinkByOwner'] as $option) {
                if ($node->hasAttribute($option)) {
                    throw new MappingException($option . ' is only allowed for ownership="link"');
                }
            }
        }
        if ($relation->getBatchChunk() !== null && !$relation->isSelectBatch()
            && $relation->getInsertBatchId() === null && $relation->getDeleteBatchId() === null
            && $relation->getUpdateBatchId() === null && $relation->getDetachBatchId() === null
        ) {
            throw new MappingException('batchChunk is only allowed when a batch operation is configured');
        }
        if ($relation->getOrphanRemovalByOwnerId() !== null && !$relation->isOrphanRemoval()) {
            throw new MappingException('orphanRemovalByOwner requires orphanRemoval="true"');
        }
    }

    private function rejectOwnedOptions(DOMElement $node, RelationMapIr $relation): void
    {
        foreach ([
            'deleteMode', 'detach', 'detachBatch', 'orphanRemoval', 'orphanRemovalByOwner',
            'insertOrder', 'insertBatch', 'deleteBatch', 'updateBatch',
        ] as $option) {
            if ($node->hasAttribute($option)) {
                $suffix = in_array($option, ['deleteMode', 'detach', 'insertOrder'], true) ? '' : ' collections';
                throw new MappingException($option . ' is only allowed for ownership="owned"' . $suffix);
            }
        }
        if ($relation->getBatchChunk() !== null && !$relation->isSelectBatch()) {
            throw new MappingException('batchChunk is only allowed for ownership="owned" collections');
        }
    }

    private function validateColumns(RelationMapIr $relation): void
    {
        $column = $relation->getSelectColumn();
        $selectParamMap = $relation->getSelectParamMap();
        $resultMap = $relation->getResultMapId();
        if ($relation->getSelectId() !== null) {
            if ($relation->getColumnPrefix() !== null) {
                throw new MappingException('columnPrefix is not allowed for association/collection with select');
            }
            if ($column === null && $selectParamMap === null) {
                throw new MappingException('association/collection with select requires column');
            }
            if ($column !== null) {
                if (!Identifier::isValid($column)) {
                    throw new MappingException("Invalid association/collection column: {$column}");
                }
            }
        } elseif ($column !== null) {
            throw new MappingException('column is only allowed for association/collection with select');
        }
        if ($relation->isSelectBatch() && $selectParamMap !== null && count($selectParamMap) > 1 && $relation->getSelectBatchId() === null) {
            throw new MappingException('batch with composite column map requires selectBatchId');
        }
        if ($relation->getUpdateBatchId() !== null && $resultMap === null) {
            throw new MappingException('updateBatch is only allowed for association/collection with resultMap');
        }
        if ($relation->getInsertBatchId() !== null && $resultMap === null) {
            throw new MappingException('insertBatch is only allowed for association/collection with resultMap');
        }
        if ($relation->getDeleteBatchId() !== null && $resultMap === null) {
            throw new MappingException('deleteBatch is only allowed for association/collection with resultMap');
        }
        if ($relation->getDetachBatchId() !== null && $resultMap === null) {
            throw new MappingException('detachBatch is only allowed for association/collection with resultMap');
        }
    }

    /**
     * @return array<string, string>
     */
    private function parseColumnMap(string $raw, DOMElement $node, string $mapId, string $property): array
    {
        $raw = trim($raw);
        if (!str_starts_with($raw, '{') || !str_ends_with($raw, '}')) {
            throw new MappingException("Invalid column mapping in <{$node->nodeName}>");
        }
        $inner = trim(substr($raw, 1, -1));
        if ($inner === '') {
            throw new MappingException("Column mapping is empty in <{$node->nodeName}>");
        }

        $map = [];
        $pairs = explode(',', $inner);
        foreach ($pairs as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                throw new MappingException("Invalid column mapping in <{$node->nodeName}>");
            }
            $parts = array_map('trim', explode('=', $pair));
            if (count($parts) !== 2) {
                throw new MappingException("Invalid column mapping pair '{$pair}' in <{$node->nodeName}>");
            }
            [$param, $column] = $parts;
            if (!Identifier::isValid($param) || !Identifier::isValid($column)) {
                throw new MappingException("Invalid column mapping pair '{$pair}' in <{$node->nodeName}>");
            }
            if (isset($map[$param])) {
                throw $this->elementError(
                    $node, "Duplicate column mapping param '{$param}' in <{$node->nodeName}> ({$mapId}.{$property})", $property,
                );
            }
            $map[$param] = $column;
        }

        return $map;
    }

    private function looksLikeColumnMap(string $value): bool
    {
        $value = trim($value);
        return str_starts_with($value, '{');
    }

    private function assertOwnership(string $ownership, string $context): void
    {
        $allowed = [
            RelationMapIr::OWNERSHIP_OWNED,
            RelationMapIr::OWNERSHIP_REFERENCE,
            RelationMapIr::OWNERSHIP_LINK,
        ];
        if (!in_array($ownership, $allowed, true)) {
            throw new MappingException("Unsupported {$context} ownership '{$ownership}'");
        }
    }

    private function assertDeleteMode(string $mode, string $context): void
    {
        $allowed = [
            RelationMapIr::DELETE_MODE_CASCADE,
            RelationMapIr::DELETE_MODE_DETACH,
        ];
        if (!in_array($mode, $allowed, true)) {
            throw new MappingException("Unsupported {$context} deleteMode '{$mode}'");
        }
    }

    private function assertInsertOrder(string $order, string $context): void
    {
        $allowed = [
            RelationMapIr::INSERT_ORDER_AFTER,
            RelationMapIr::INSERT_ORDER_BEFORE,
        ];
        if (!in_array($order, $allowed, true)) {
            throw new MappingException("Unsupported {$context} insertOrder '{$order}'");
        }
    }
}
