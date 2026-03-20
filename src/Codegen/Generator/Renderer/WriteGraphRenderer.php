<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Renderer;

use Archetype\Codegen\Generator\CodeWriter;
use Archetype\Codegen\Generator\CollectionKeyColumnCandidates;
use Archetype\Codegen\Generator\CollectionKeyMutationDetector;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\ResultMapTokenPropertyResolver;
use Archetype\Codegen\Generator\StatementPatternSql;
use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\EmbeddableMapIr;
use Archetype\Codegen\Ir\FieldMapIr;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteFieldIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class WriteGraphRenderer
{
    private const int DEFAULT_BATCH_CHUNK = 1000;
    private int $embeddableCounter = 0;
    private L2CollectionCachePlanner $collectionCachePlanner;
    private L2CacheSyncRenderer $l2CacheSyncRenderer;

    public function __construct(
        private readonly GeneratorContext $context
    ) {
        $this->collectionCachePlanner = new L2CollectionCachePlanner($this->context);
        $this->l2CacheSyncRenderer = new L2CacheSyncRenderer();
    }

    /**
     * @return string[]
     */
    public function render(MapperIr $mapper): array
    {
        $this->embeddableCounter = 0;
        $methods = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            $insertIds = $resultMap->getInsertIds();
            if ($insertIds !== []) {
                $methods[] = $this->renderInsertGraph($mapper, $resultMap, $insertIds);
            }
            $updateIds = $resultMap->getUpdateIds();
            $hasOwnedUpdates = $this->hasOwnedUpdates($mapper, $resultMap);
            if ($this->shouldRenderUpdateGraph($updateIds, $hasOwnedUpdates)) {
                $methods[] = $this->renderUpdateGraph($mapper, $resultMap, $updateIds);
            }
            if ($updateIds !== [] && $hasOwnedUpdates) {
                $methods[] = $this->renderUpdateGraphFields($mapper, $resultMap, $updateIds);
            }
            if ($updateIds !== []) {
                $methods[] = $this->renderUpdateSelf($mapper, $resultMap, $updateIds);
                $methods[] = $this->renderUpdateFields($mapper, $resultMap, $updateIds);
                $methods[] = $this->renderSupportsUpdateFields($mapper, $resultMap, $updateIds);
                $methods[] = $this->renderUpdateFieldsAllowlist($mapper, $resultMap, $updateIds);
            }
            $methods[] = $this->renderPersistMissingId($resultMap);
            $methods[] = $this->renderSnapshot($mapper, $resultMap, $updateIds);
            $deleteIds = $resultMap->getDeleteIds();
            if ($deleteIds !== []) {
                $methods[] = $this->renderDeleteGraph($mapper, $resultMap, $deleteIds);
            }
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval()) {
                    continue;
                }
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $orphanByOwnerId = $relation->getOrphanRemovalByOwnerId();
                if ($orphanByOwnerId !== null) {
                    $statement = $this->requireStatement($mapper, $orphanByOwnerId, StatementIr::KIND_DELETE);
                    $methods[] = $this->renderOrphanRemovalByOwnerMethod($mapper, $resultMap, $relation, $statement);
                }
                $target = $this->resolveRelationTargetMap($mapper, $relation);
                $deleteBatchId = $relation->getDeleteBatchId();
                if ($deleteBatchId === null && ($target === null || $target->getDeleteIds() === [])) {
                    continue;
                }
                $methods[] = $this->renderOrphanRemovalMethod($mapper, $resultMap, $relation, $target);
            }
        }
        return $methods;
    }

    /**
     * @return string[]
     */
    public function renderInterfaceMethods(MapperIr $mapper): array
    {
        if (!$this->shouldImplementInterface($mapper)) {
            return [];
        }
        $methods = [];
        $methods[] = $this->renderInterfaceInsertGraph($mapper);
        $methods[] = $this->renderInterfaceUpdateGraph($mapper);
        $methods[] = $this->renderInterfaceDeleteGraph($mapper);
        $methods[] = $this->renderInterfaceRemoveOrphans($mapper);
        $methods[] = $this->renderInterfaceRemoveOrphansByOwner($mapper);
        $methods[] = $this->renderInterfaceExtractId($mapper);
        $methods[] = $this->renderInterfaceIdentityType($mapper);
        $methods[] = $this->renderInterfacePersistMissingIdPolicy($mapper);
        $methods[] = $this->renderInterfaceSnapshotEntity($mapper);
        $methods[] = $this->renderInterfaceSupportsFieldUpdate($mapper);
        $methods[] = $this->renderInterfaceUpdateFieldsAllowlistUnified($mapper);
        return $methods;
    }

    public function shouldImplementInterface(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getInsertIds() !== []) {
                return true;
            }
            if ($resultMap->getUpdateIds() !== []) {
                return true;
            }
            if ($resultMap->getDeleteIds() !== []) {
                return true;
            }
        }
        return false;
    }

    private function batchChunkSize(RelationMapIr $relation): int
    {
        return $relation->getBatchChunk() ?? self::DEFAULT_BATCH_CHUNK;
    }

    /**
     * @return string[]
     */
    private function renderBatchChunkCall(
        string $itemsVar,
        string $method,
        int $chunkSize,
        int $counter,
        int $indent = 0
    ): array {
        $pad = str_repeat('    ', $indent);
        $chunkVar = '$__chunk' . $counter;
        $countVar = '$__chunkCount' . $counter;
        $itemVar = '$__chunkItem' . $counter;
        $lines = [];
        $lines[] = "{$pad}if (is_iterable({$itemsVar})) {";
        $lines[] = "{$pad}    {$chunkVar} = [];";
        $lines[] = "{$pad}    {$countVar} = 0;";
        $lines[] = "{$pad}    foreach ({$itemsVar} as {$itemVar}) {";
        $lines[] = "{$pad}        {$chunkVar}[] = {$itemVar};";
        $lines[] = "{$pad}        {$countVar}++;";
        $lines[] = "{$pad}        if ({$countVar} === {$chunkSize}) {";
        $lines[] = "{$pad}            \$this->{$method}({$chunkVar});";
        $lines[] = "{$pad}            {$chunkVar} = [];";
        $lines[] = "{$pad}            {$countVar} = 0;";
        $lines[] = "{$pad}        }";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}    if ({$chunkVar} !== []) {";
        $lines[] = "{$pad}        \$this->{$method}({$chunkVar});";
        $lines[] = "{$pad}    }";
        $lines[] = "{$pad}}";
        return $lines;
    }

    /**
     * @param string[] $insertIds
     */
    private function renderInsertGraph(MapperIr $mapper, ResultMapIr $resultMap, array $insertIds): string
    {
        $primaryId = $insertIds[0] ?? null;
        if ($primaryId === null) {
            throw new \RuntimeException('Insert statements list must not be empty.');
        }
        $statement = $this->requireStatement($mapper, $primaryId, StatementIr::KIND_INSERT);
        $methodName = $this->context->insertGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->renderIdentityKeyLines($mapper, $resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheSyncClient = $statement->getClient();

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['insert_before'], true)
        );

        $needsInsertResult = $this->needsInsertResult($resultMap, $statement);
        $call = $this->renderStatementCall($mapper, $statement, $resultMap, $entityVar, $needsInsertResult);
        $lines = array_merge($lines, $call);

        if ($resultMap->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED) {
            $idProperty = $this->resultMapIdProperty($resultMap);
            if ($idProperty !== null) {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $idProperty);
                $propExpr = var_export($idProperty, true);
                $lines[] = "\$__id = {$readExpr};";
                $lines[] = "if (\$__id === null || \$__id === 0 || \$__id === '') {";
                if ($needsInsertResult) {
                    $lines[] = "    \\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$entityVar}, {$propExpr}, \$__insertResult);";
                } else {
                    $lines[] = "    throw new \\RuntimeException('Generated id was not assigned for {$methodName}');";
                }
                $lines[] = "}";
            }
        }

        if (count($insertIds) > 1) {
            foreach (array_slice($insertIds, 1) as $insertId) {
                $extra = $this->requireStatement($mapper, $insertId, StatementIr::KIND_INSERT);
                if ($cacheSyncClient !== null && $cacheSyncClient !== $extra->getClient()) {
                    $cacheSyncClient = null;
                }
                $lines = array_merge(
                    $lines,
                    $this->renderStatementCall($mapper, $extra, $resultMap, $entityVar, false)
                );
            }
        }
        if ($identityKeyLines !== null) {
            $lines = array_merge($lines, $identityKeyLines);
            $lines[] = "if (\$__key !== null) {";
            $lines[] = "    \$this->identityPut({$identityTypeLiteral}, \$__key, {$entityVar});";
            if ($resultMap->hasCache()) {
                foreach ($this->renderEntityCacheSyncAfterWrite(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    '$__key',
                    $cacheSyncClient
                ) as $cacheLine) {
                    $lines[] = '    ' . $cacheLine;
                }
            }
            $lines[] = "}";
        }

        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['insert_after'], true)
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkInsertRelations($mapper, $resultMap, $entityVar)
        );
        $lines = array_merge(
            $lines,
            $this->renderCollectionCacheSyncAfterWrite(
                $mapper,
                $resultMap,
                null,
                $entityVar,
                true,
                null,
                null,
                StatementIr::KIND_INSERT
            )
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateGraph(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_before'])
        );
        if ($updateIds !== []) {
            $updateMethod = $this->context->updateSelfMethodName($resultMap);
            $lines[] = "\$this->{$updateMethod}({$entityVar});";
        }
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_after'])
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkUpdateRelations($mapper, $resultMap, $entityVar)
        );
        if ($updateIds === []) {
            $lines = array_merge(
                $lines,
                $this->renderCollectionCacheSyncAfterWrite(
                    $mapper,
                    $resultMap,
                    null,
                    $entityVar,
                    true,
                    null,
                    null,
                    StatementIr::KIND_UPDATE
                )
            );
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateGraphFields(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateGraphFieldsMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $fieldsVar = '$fields';
        $updateMethod = $this->context->updateFieldsMethodName($resultMap);

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_before'])
        );
        $lines[] = "\$this->{$updateMethod}({$entityVar}, {$fieldsVar});";
        $lines = array_merge(
            $lines,
            $this->renderOwnedUpdates($mapper, $resultMap, $entityVar, $ownedPlan['insert_after'])
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkUpdateRelations($mapper, $resultMap, $entityVar)
        );

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderSupportsUpdateFields(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->supportsUpdateFieldsMethodName($resultMap);
        $supported = 'true';
        foreach ($updateIds as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
            if (!$this->statementHasParam($statement, 'fields')) {
                $supported = 'false';
                break;
            }
        }

        return <<<PHP
    public function {$methodName}(): bool
    {
        return {$supported};
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateFieldsAllowlist(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateFieldsAllowlistMethodName($resultMap);
        $items = $this->buildUpdateAllowlistItems($mapper, $resultMap, $updateIds);
        $body = $items === [] ? 'return [];' : 'return [' . implode(', ', $items) . '];';

        return <<<PHP
    public function {$methodName}(): array
    {
        {$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    /**
     * @param string[] $updateIds
     * @return string[]
     */
    private function buildUpdateAllowlistItems(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): array
    {
        $items = [];
        $seen = [];
        foreach ($updateIds as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
            foreach ($this->buildUpdateAllowlistItemsForStatement($mapper, $resultMap, $statement) as $item) {
                if (isset($seen[$item])) {
                    continue;
                }
                $seen[$item] = true;
                $items[] = var_export($item, true) . ' => true';
            }
        }
        return $items;
    }

    /**
     * @return string[]
     */
    private function buildUpdateAllowlistItemsForStatement(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        StatementIr $statement
    ): array {
        $items = [];
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap !== null) {
            foreach ($writeMap->getFields() as $field) {
                $write = $field->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $items[] = $field->getProperty();
            }
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                $write = $embeddable->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                if ($embeddableMap === null) {
                    continue;
                }
                $prefix = $embeddable->getColumnPrefix() ?? '';
                foreach ($embeddableMap->getFields() as $field) {
                    $items[] = $prefix . $field->getColumn();
                }
            }
            return $items;
        }
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                continue;
            }
            $items[] = $field->getProperty();
        }
        return $items;
    }

    /**
     * @param string[] $updateIds
     */
    private function shouldRenderUpdateGraph(array $updateIds, bool $hasOwnedUpdates): bool
    {
        return $updateIds !== [] || $hasOwnedUpdates;
    }

    private function hasOwnedUpdates(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        foreach ($relations as $relation) {
            if ($relation->getOwnership() === RelationMapIr::OWNERSHIP_LINK) {
                return true;
            }
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $relation->getUpdateBatchId() !== null) {
                return true;
            }
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target !== null && $target->getUpdateIds() !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateSelf(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateSelfMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $usesOwnerCollectionCache = $this->usesOwnerCollectionCache($mapper, $resultMap);
        $usesTargetCollectionCache = $this->usesTargetCollectionCache($mapper, $resultMap);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheIdentityKeyLines = ($resultMap->hasCache() || $usesOwnerCollectionCache || $usesTargetCollectionCache)
            ? $this->renderIdentityKeyLines($mapper, $resultMap, $entityVar)
            : null;
        $usesCollectionCacheKeyEviction = $cacheIdentityKeyLines !== null
            && ($usesOwnerCollectionCache || $usesTargetCollectionCache);
        $statements = [];
        foreach ($updateIds as $updateId) {
            $statements[] = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
        }
        $cacheSyncClient = $this->resolveWriteClient($statements);

        $optimisticStatement = null;
        foreach ($statements as $statement) {
            if ($statement->isOptimisticLock()) {
                if ($optimisticStatement !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimisticStatement = $statement;
            }
        }

        $versionProperty = $optimisticStatement?->getVersionProperty();
        $versionReadExpr = null;
        $versionAssignLine = null;
        if ($optimisticStatement !== null && $versionProperty !== null) {
            $versionReadExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $versionProperty);
            $versionAssignLine = $this->renderAssignLine($mapper, $resultMap, $entityVar, $versionProperty, '$__version + 1');
        }

        $lines = [];
        $collectionFieldsVar = null;
        $collectionFieldExprs = [];
        foreach ($statements as $statement) {
            if (!$this->statementHasParam($statement, 'fields')) {
                continue;
            }
            $collectionFieldExprs[] = $this->renderDefaultUpdateFields($mapper, $statement, $resultMap);
        }
        if ($collectionFieldExprs !== []) {
            $collectionFieldsVar = '$__collectionFields';
            $fieldsExpr = count($collectionFieldExprs) === 1
                ? $collectionFieldExprs[0]
                : 'array_replace(' . implode(', ', $collectionFieldExprs) . ')';
            $lines[] = "{$collectionFieldsVar} = {$fieldsExpr};";
        }
        if ($cacheIdentityKeyLines !== null) {
            $lines = array_merge($lines, $cacheIdentityKeyLines);
            if ($usesCollectionCacheKeyEviction) {
                $lines[] = "\$__collectionSnapshot = \$this->snapshotGet({$identityTypeLiteral}, \$__key);";
            }
        }
        if ($optimisticStatement !== null && $versionReadExpr !== null) {
            $lines[] = "\$__version = {$versionReadExpr};";
        }
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            $cacheSyncClient,
            $entityVar,
            $usesCollectionCacheKeyEviction,
            $usesCollectionCacheKeyEviction ? '$__collectionSnapshot' : null,
            $collectionFieldsVar,
            StatementIr::KIND_UPDATE
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($statements as $statement) {
            $extraArgs = [];
            if ($this->statementHasParam($statement, 'fields')) {
                $extraArgs['fields'] = $this->renderDefaultUpdateFields($mapper, $statement, $resultMap);
            }
            if ($statement === $optimisticStatement) {
                $lines = array_merge($lines, $this->renderStatementCallWithTarget(
                    $mapper,
                    $statement,
                    $resultMap,
                    $entityVar,
                    '$this->dataAccess',
                    true,
                    $extraArgs
                ));
                $lines = array_merge($lines, $this->renderOptimisticLockCheck($entityVar, $statement));
                if ($versionAssignLine !== null) {
                    $lines[] = $versionAssignLine;
                }
            } else {
                $lines = array_merge($lines, $this->renderStatementCallWithTarget(
                    $mapper,
                    $statement,
                    $resultMap,
                    $entityVar,
                    '$this->dataAccess',
                    false,
                    $extraArgs
                ));
            }
        }
        if ($resultMap->hasCache() && $cacheIdentityKeyLines !== null) {
            $lines[] = "if (\$__key !== null) {";
            foreach ($this->renderEntityCacheSyncAfterWrite(
                $mapper,
                $resultMap,
                $entityVar,
                '$__key',
                $cacheSyncClient
            ) as $cacheLine) {
                $lines[] = '    ' . $cacheLine;
            }
            $lines[] = "}";
        }
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderUpdateFields(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->updateFieldsMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $usesOwnerCollectionCache = $this->usesOwnerCollectionCache($mapper, $resultMap);
        $usesTargetCollectionCache = $this->usesTargetCollectionCache($mapper, $resultMap);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $cacheIdentityKeyLines = ($resultMap->hasCache() || $usesOwnerCollectionCache || $usesTargetCollectionCache)
            ? $this->renderIdentityKeyLines($mapper, $resultMap, $entityVar)
            : null;
        $usesCollectionCacheKeyEviction = $cacheIdentityKeyLines !== null
            && ($usesOwnerCollectionCache || $usesTargetCollectionCache);
        $statements = [];
        foreach ($updateIds as $updateId) {
            $statements[] = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
        }
        $cacheSyncClient = $this->resolveWriteClient($statements);

        $optimisticStatement = null;
        foreach ($statements as $statement) {
            if ($statement->isOptimisticLock()) {
                if ($optimisticStatement !== null) {
                    throw new \RuntimeException('Only one optimisticLock statement is allowed per update chain.');
                }
                $optimisticStatement = $statement;
            }
        }

        foreach ($statements as $statement) {
            if (!$this->statementHasParam($statement, 'fields')) {
                $statementId = $statement->getId();
                $lines = ["throw new \\RuntimeException(\"Partial update requires 'fields' param for {$statementId}.\");"];
                $body = CodeWriter::fromLines($lines);
                return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): void
    {
{$body}
    }
PHP;
            }
        }

        $versionProperty = $optimisticStatement?->getVersionProperty();
        $versionReadExpr = null;
        $versionAssignLine = null;
        if ($optimisticStatement !== null && $versionProperty !== null) {
            $versionReadExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $versionProperty);
            $versionAssignLine = $this->renderAssignLine($mapper, $resultMap, $entityVar, $versionProperty, '$__version + 1');
        }

        $lines = [
            'if ($fields === []) {',
            '    return;',
            '}',
        ];
        if ($cacheIdentityKeyLines !== null) {
            $lines = array_merge($lines, $cacheIdentityKeyLines);
            if ($usesCollectionCacheKeyEviction) {
                $lines[] = "\$__collectionSnapshot = \$this->snapshotGet({$identityTypeLiteral}, \$__key);";
            }
        }
        if ($optimisticStatement !== null && $versionProperty !== null) {
            $propExpr = var_export($versionProperty, true);
            $lines[] = "if (!array_key_exists({$propExpr}, \$fields)) {";
            $lines[] = "    \$fields[{$propExpr}] = true;";
            $lines[] = "}";
        }
        if ($optimisticStatement !== null && $versionReadExpr !== null) {
            $lines[] = "\$__version = {$versionReadExpr};";
        }
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            $cacheSyncClient,
            $entityVar,
            $usesCollectionCacheKeyEviction,
            $usesCollectionCacheKeyEviction ? '$__collectionSnapshot' : null,
            '$fields',
            StatementIr::KIND_UPDATE
        );
        $lines = array_merge($lines, $collectionCacheSetup);

        foreach ($statements as $idx => $statement) {
            $allowed = $this->buildUpdateAllowlistItemsForStatement($mapper, $resultMap, $statement);
            if ($allowed !== []) {
                $lines[] = "\$__fields{$idx} = array_intersect_key(\$fields, [" . implode(', ', array_map(static fn(string $name): string => var_export($name, true) . ' => true', $allowed)) . "]);";
                $lines[] = "if (\$__fields{$idx} !== []) {";
                $fieldsVar = "\$__fields{$idx}";
            } else {
                $fieldsVar = '$fields';
            }

            $extraArgs = ['fields' => $fieldsVar];
            if ($statement === $optimisticStatement) {
                $lines = array_merge(
                    $lines,
                    $this->renderStatementCallWithTarget(
                        $mapper,
                        $statement,
                        $resultMap,
                        $entityVar,
                        '$this->dataAccess',
                        true,
                        $extraArgs
                    ),
                    $this->renderOptimisticLockCheck($entityVar, $statement)
                );
                if ($versionAssignLine !== null) {
                    $lines[] = $versionAssignLine;
                }
            } else {
                $lines = array_merge(
                    $lines,
                    $this->renderStatementCallWithTarget(
                        $mapper,
                        $statement,
                        $resultMap,
                        $entityVar,
                        '$this->dataAccess',
                        false,
                        $extraArgs
                    )
                );
            }
            if ($allowed !== []) {
                $lines[] = "}";
            }
        }
        if ($resultMap->hasCache() && $cacheIdentityKeyLines !== null) {
            $lines[] = "if (\$__key !== null) {";
            foreach ($this->renderEntityCacheSyncAfterWrite(
                $mapper,
                $resultMap,
                $entityVar,
                '$__key',
                $cacheSyncClient
            ) as $cacheLine) {
                $lines[] = '    ' . $cacheLine;
            }
            $lines[] = "}";
        }
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity, array \$fields): void
    {
{$body}
    }
PHP;
    }

    private function renderPersistMissingId(ResultMapIr $resultMap): string
    {
        $methodName = $this->context->persistMissingIdMethodName($resultMap);
        $mode = $resultMap->getPersistMissingId();
        $modeExpr = var_export($mode, true);

        return <<<PHP
    public function {$methodName}(): string
    {
        return {$modeExpr};
    }
PHP;
    }

    /**
     * @param string[] $updateIds
     */
    private function renderSnapshot(MapperIr $mapper, ResultMapIr $resultMap, array $updateIds): string
    {
        $methodName = $this->context->snapshotMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';

        $properties = [];
        if ($updateIds !== []) {
            $seen = [];
            foreach ($updateIds as $updateId) {
                $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
                $writeMap = $this->resolveWriteMap($mapper, $statement);
                if ($writeMap !== null) {
                    foreach ($writeMap->getFields() as $field) {
                        $write = $field->getWrite();
                        if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                            continue;
                        }
                        $key = $field->getProperty();
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $properties[$key] = $key;
                    }
                    foreach ($writeMap->getEmbeddables() as $embeddable) {
                        $write = $embeddable->getWrite();
                        if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                            continue;
                        }
                        $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                        if ($embeddableMap === null) {
                            continue;
                        }
                        $prefix = $embeddable->getColumnPrefix() ?? '';
                        foreach ($embeddableMap->getFields() as $field) {
                            $column = $prefix . $field->getColumn();
                            if (isset($seen[$column])) {
                                continue;
                            }
                            $seen[$column] = true;
                            $properties[$column] = $embeddable->getProperty() . '.' . $field->getProperty();
                        }
                    }
                } else {
                    foreach ($resultMap->getFields() as $field) {
                        if ($field->getKind() === FieldMapIr::KIND_ID) {
                            continue;
                        }
                        $key = $field->getProperty();
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $properties[$key] = $key;
                    }
                }
            }
        } else {
            foreach ($resultMap->getFields() as $field) {
                $properties[$field->getProperty()] = $field->getProperty();
            }
        }

        $lines = [];
        if ($properties === []) {
            $lines[] = 'return [];';
        } else {
            $lines[] = 'return [';
            foreach ($properties as $key => $property) {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = '    ' . var_export($key, true) . ' => ' . $readExpr . ',';
            }
            $lines[] = '];';
        }

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): array
    {
{$body}
    }
PHP;
    }

    /**
     * @param string[] $deleteIds
     */
    private function renderDeleteGraph(MapperIr $mapper, ResultMapIr $resultMap, array $deleteIds): string
    {
        $methodName = $this->context->deleteGraphMethodName($resultMap);
        $entityType = '\\' . ltrim($resultMap->getType(), '\\');
        $entityVar = '$entity';
        $identityKeyLines = $this->renderIdentityKeyLines($mapper, $resultMap, $entityVar);
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);

        $lines = [];
        $ownedPlan = $this->splitOwnedRelations($resultMap);
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['delete_before'], false)
        );
        $lines = array_merge(
            $lines,
            $this->renderLinkDeleteRelations($mapper, $resultMap, $entityVar)
        );
        $lines = array_merge(
            $lines,
            $this->renderDetachRelations($mapper, $resultMap, $entityVar, $ownedPlan['detach'])
        );
        [$collectionCacheSetup, $collectionCacheAction] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            null,
            $entityVar,
            true,
            null,
            null,
            StatementIr::KIND_DELETE
        );
        $lines = array_merge($lines, $collectionCacheSetup);
        foreach ($deleteIds as $deleteId) {
            $statement = $this->requireStatement($mapper, $deleteId, StatementIr::KIND_DELETE);
            $lines = array_merge($lines, $this->renderStatementCallWithTarget(
                $mapper,
                $statement,
                $resultMap,
                $entityVar,
                '$this->dataAccess',
                false
            ));
        }
        if ($identityKeyLines !== null) {
            $lines = array_merge($lines, $identityKeyLines);
            $lines[] = "if (\$__key !== null) {";
            $lines[] = "    \$this->identityRemove({$identityTypeLiteral}, \$__key);";
            if ($resultMap->hasCache()) {
                $lines[] = "    \$this->l2EntityCacheEvict({$identityTypeLiteral}, \$__key);";
            }
            $lines[] = "}";
        }
        $lines = array_merge(
            $lines,
            $this->renderOwnedRelations($mapper, $resultMap, $entityVar, $ownedPlan['delete_after'], false)
        );
        $lines = array_merge($lines, $collectionCacheAction);

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$entityType} \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderOrphanRemovalMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        ?ResultMapIr $targetMap
    ): string {
        $methodName = $this->context->orphanRemovalMethodName($ownerMap, $relation->getProperty());
        $deleteBatchId = $relation->getDeleteBatchId();

        $lines = [];
        if ($deleteBatchId !== null) {
            $lines = array_merge(
                $lines,
                $this->renderBatchChunkCall('$items', $deleteBatchId, $this->batchChunkSize($relation), 1)
            );
        } else {
            if ($targetMap === null) {
                throw new \RuntimeException(
                    "Orphan removal for '{$relation->getProperty()}' requires delete or deleteBatch"
                );
            }
            $childMethod = $this->context->deleteGraphMethodName($targetMap);
            $lines[] = "foreach (\$items as \$item) {";
            $lines[] = "    if (\$item === null) {";
            $lines[] = "        continue;";
            $lines[] = "    }";
            $lines[] = "    \$this->{$childMethod}(\$item);";
            $lines[] = "}";
        }
        $lines = array_merge($lines, $this->renderCollectionCacheSyncAfterWrite($mapper, $ownerMap, null));

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}(iterable \$items): void
    {
{$body}
    }
PHP;
    }

    private function renderOrphanRemovalByOwnerMethod(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        StatementIr $statement
    ): string {
        $methodName = $this->context->orphanRemovalByOwnerMethodName($ownerMap, $relation->getProperty());
        $ownerType = '\\' . ltrim($ownerMap->getType(), '\\');
        $ownerVar = '$owner';

        $lines = $this->renderRelationStatementCall($mapper, $statement, $ownerMap, $ownerVar, null, null);
        $lines = array_merge($lines, $this->renderCollectionCacheSyncAfterWrite($mapper, $ownerMap, $statement->getClient(), $ownerVar, true));
        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function {$methodName}({$ownerType} \$owner): void
    {
{$body}
    }
PHP;
    }

    /**
     * @return string[]
     */
    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderOwnedRelations(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations,
        bool $isInsert
    ): array {
        $lines = [];
        $counter = 0;
        foreach ($relations as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target === null) {
                continue;
            }
            $childMethod = $isInsert
                ? $this->context->insertGraphMethodName($target)
                : $this->context->deleteGraphMethodName($target);
            $counter++;
            $relVar = '$__rel' . $counter;
            $itemVar = '$__item' . $counter;
            $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
            $lines[] = "{$relVar} = {$readExpr};";
            if ($isInsert && $relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $insertBatchId = $relation->getInsertBatchId();
                if ($insertBatchId !== null) {
                    $lines = array_merge(
                        $lines,
                        $this->renderBatchChunkCall($relVar, $insertBatchId, $this->batchChunkSize($relation), $counter)
                    );
                    continue;
                }
            }
            if (!$isInsert && $relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $deleteBatchId = $relation->getDeleteBatchId();
                if ($deleteBatchId !== null) {
                    $lines = array_merge(
                        $lines,
                        $this->renderBatchChunkCall($relVar, $deleteBatchId, $this->batchChunkSize($relation), $counter)
                    );
                    continue;
                }
            }
            $hasTargetOp = $isInsert
                ? $target->getInsertIds() !== []
                : $target->getDeleteIds() !== [];
            if (!$hasTargetOp) {
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                    $lines[] = "    \$this->{$childMethod}({$relVar});";
                $lines[] = "}";
                continue;
            }
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = "            continue;";
            $lines[] = "        }";
            $lines[] = "        \$this->{$childMethod}({$itemVar});";
            $lines[] = "    }";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderOwnedUpdates(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations
    ): array {
        $lines = [];
        $counter = 0;
        foreach ($relations as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            if ($target === null) {
                continue;
            }
            $counter++;
            $relVar = '$__rel' . $counter;
            $itemVar = '$__item' . $counter;
            $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
            $lines[] = "{$relVar} = {$readExpr};";
            $updateBatchId = $relation->getKind() === RelationMapIr::KIND_COLLECTION
                ? $relation->getUpdateBatchId()
                : null;
            if ($updateBatchId !== null) {
                $lines = array_merge(
                    $lines,
                    $this->renderBatchChunkCall($relVar, $updateBatchId, $this->batchChunkSize($relation), $counter)
                );
                continue;
            }
            if ($target->getUpdateIds() === []) {
                continue;
            }
            $childMethod = $this->context->updateGraphMethodName($target);
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                $lines[] = "    \$this->{$childMethod}({$relVar});";
                $lines[] = "}";
                continue;
            }
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = "            continue;";
            $lines[] = "        }";
            $lines[] = "        \$this->{$childMethod}({$itemVar});";
            $lines[] = "    }";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @param RelationMapIr[] $relations
     * @return string[]
     */
    private function renderDetachRelations(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $relations
    ): array
    {
        $lines = [];
        $counter = 0;
        foreach ($relations as $relation) {
            $detachId = $relation->getDetachId();
            $detachBatchId = $relation->getDetachBatchId();
            if ($detachId === null && $detachBatchId === null) {
                continue;
            }
            if ($detachBatchId !== null && $relation->getKind() === RelationMapIr::KIND_COLLECTION) {
                $counter++;
                $relVar = '$__rel' . $counter;
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
                $lines[] = "{$relVar} = {$readExpr};";
                $lines = array_merge(
                    $lines,
                    $this->renderBatchChunkCall($relVar, $detachBatchId, $this->batchChunkSize($relation), $counter)
                );
                continue;
            }
            if ($detachId === null) {
                continue;
            }
            $statement = $this->requireDetachStatement($mapper, $detachId);
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
            if (!$needsChild) {
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
                continue;
            }
            if ($target === null) {
                throw new \RuntimeException(
                    "Detach statement '{$detachId}' requires relation '{$relation->getProperty()}' to define resultMap"
                );
            }
            $counter++;
            $relVar = '$__rel' . $counter;
            $itemVar = '$__item' . $counter;
            $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $relation->getProperty());
            $childVar = $relation->getKind() === RelationMapIr::KIND_ASSOCIATION ? $relVar : $itemVar;
            [$specs, ] = $this->relationStatementArgSpecs(
                $mapper,
                $statement,
                $resultMap,
                $entityVar,
                $target,
                $childVar
            );
            [$ownerSetup, $args] = $this->splitRelationArgSpecs($specs, $counter);
            foreach ($ownerSetup as $line) {
                $lines[] = $line;
            }
            $argsList = $this->context->renderArgsListFromStrings($args);
            $method = $statement->getId();
            $lines[] = "{$relVar} = {$readExpr};";
            if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
                $lines[] = "if ({$relVar} !== null) {";
                $lines[] = "    \$this->{$method}({$argsList});";
                $lines[] = "}";
                continue;
            }
            $lines[] = "if (is_iterable({$relVar})) {";
            $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
            $lines[] = "        if ({$itemVar} === null) {";
            $lines[] = "            continue;";
            $lines[] = "        }";
            $lines[] = "        \$this->{$method}({$argsList});";
            $lines[] = "    }";
            $lines[] = "}";
        }
        return $lines;
    }

    /**
     * @return RelationMapIr[]
     */
    private function collectLinkRelations(ResultMapIr $resultMap): array
    {
        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        $links = [];
        foreach ($relations as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                continue;
            }
            $links[] = $relation;
        }
        return $links;
    }

    /**
     * @return string[]
     */
    private function renderLinkInsertRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $linkId = $relation->getLinkId();
            if ($linkId === null) {
                continue;
            }
            $statement = $this->requireStatement($mapper, $linkId, StatementIr::KIND_INSERT);
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'link'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderLinkUpdateRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
            if ($unlinkByOwnerId !== null) {
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new \RuntimeException("Missing statement '{$unlinkByOwnerId}'");
                }
                $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
                if ($needsChild) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
            }
            $linkId = $relation->getLinkId();
            if ($linkId === null) {
                continue;
            }
            $statement = $this->requireStatement($mapper, $linkId, StatementIr::KIND_INSERT);
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'link'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderLinkDeleteRelations(MapperIr $mapper, ResultMapIr $resultMap, string $entityVar): array
    {
        $lines = [];
        $counter = 0;
        foreach ($this->collectLinkRelations($resultMap) as $relation) {
            $target = $this->resolveRelationTargetMap($mapper, $relation);
            $unlinkByOwnerId = $relation->getUnlinkByOwnerId();
            if ($unlinkByOwnerId !== null) {
                $statement = $mapper->getStatement($unlinkByOwnerId);
                if ($statement === null) {
                    throw new \RuntimeException("Missing statement '{$unlinkByOwnerId}'");
                }
                $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $resultMap, $target);
                if ($needsChild) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$unlinkByOwnerId}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
                $lines = array_merge(
                    $lines,
                    $this->renderRelationStatementCall($mapper, $statement, $resultMap, $entityVar, null, null)
                );
                continue;
            }
            $unlinkId = $relation->getUnlinkId();
            if ($unlinkId === null) {
                continue;
            }
            $statement = $mapper->getStatement($unlinkId);
            if ($statement === null) {
                throw new \RuntimeException("Missing statement '{$unlinkId}'");
            }
            $counter++;
            $lines = array_merge(
                $lines,
                $this->renderRelationStatementLoop(
                    $mapper,
                    $resultMap,
                    $relation,
                    $statement,
                    $entityVar,
                    $target,
                    $counter,
                    'unlink'
                )
            );
        }
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementLoop(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        StatementIr $statement,
        string $ownerVar,
        ?ResultMapIr $target,
        int $counter,
        string $label
    ): array {
        $needsChild = $this->relationStatementNeedsChild($mapper, $statement, $ownerMap, $target);
        if (!$needsChild) {
            return $this->renderRelationStatementCall($mapper, $statement, $ownerMap, $ownerVar, null, null);
        }
        if ($target === null) {
            throw new \RuntimeException(
                "{$label} statement '{$statement->getId()}' requires relation '{$relation->getProperty()}' to define resultMap"
            );
        }
        $lines = [];
        $relVar = '$__rel' . $counter;
        $itemVar = '$__item' . $counter;
        $readExpr = $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $relation->getProperty());
        $childVar = $relation->getKind() === RelationMapIr::KIND_ASSOCIATION ? $relVar : $itemVar;
        [$specs, ] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            $ownerVar,
            $target,
            $childVar
        );
        [$ownerSetup, $args] = $this->splitRelationArgSpecs($specs, $counter);
        foreach ($ownerSetup as $line) {
            $lines[] = $line;
        }
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $statement->getId();
        $lines[] = "{$relVar} = {$readExpr};";
        if ($relation->getKind() === RelationMapIr::KIND_ASSOCIATION) {
            $lines[] = "if ({$relVar} !== null) {";
            $lines[] = "    \$this->{$method}({$argsList});";
            $lines[] = "}";
            return $lines;
        }
        $lines[] = "if (is_iterable({$relVar})) {";
        $lines[] = "    foreach ({$relVar} as {$itemVar}) {";
        $lines[] = "        if ({$itemVar} === null) {";
        $lines[] = "            continue;";
        $lines[] = "        }";
        $lines[] = "        \$this->{$method}({$argsList});";
        $lines[] = "    }";
        $lines[] = "}";
        return $lines;
    }

    private function relationStatementNeedsChild(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        ?ResultMapIr $childMap
    ): bool {
        [, $needsChild] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            '$__owner',
            $childMap,
            '$__child'
        );
        return $needsChild;
    }

    /**
     * @return array{
     *   insert_before: RelationMapIr[],
     *   insert_after: RelationMapIr[],
     *   delete_before: RelationMapIr[],
     *   delete_after: RelationMapIr[],
     *   detach: RelationMapIr[]
     * }
     */
    private function splitOwnedRelations(ResultMapIr $resultMap): array
    {
        $insertBefore = [];
        $insertAfter = [];
        $deleteBefore = [];
        $deleteAfter = [];
        $detach = [];

        $relations = array_merge($resultMap->getAssociations(), $resultMap->getCollections());
        foreach ($relations as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            $insertBeforeFlag = $relation->getInsertOrder() === RelationMapIr::INSERT_ORDER_BEFORE;
            if ($insertBeforeFlag) {
                $insertBefore[] = $relation;
            } else {
                $insertAfter[] = $relation;
            }
            if ($relation->getDeleteMode() === RelationMapIr::DELETE_MODE_DETACH) {
                $detach[] = $relation;
                continue;
            }
            if ($insertBeforeFlag) {
                $deleteAfter[] = $relation;
            } else {
                $deleteBefore[] = $relation;
            }
        }

        return [
            'insert_before' => $insertBefore,
            'insert_after' => $insertAfter,
            'delete_before' => $deleteBefore,
            'delete_after' => $deleteAfter,
            'detach' => $detach,
        ];
    }

    /**
     * @return string[]
     */
    private function renderStatementCall(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        bool $captureResult,
        array $extraArgs = []
    ): array {
        return $this->renderStatementCallWithTarget(
            $mapper,
            $statement,
            $resultMap,
            $entityVar,
            '$this',
            $captureResult,
            $extraArgs,
            '$__insertResult'
        );
    }

    /**
     * @return string[]
     */
    private function renderStatementCallWithTarget(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        string $targetExpr,
        bool $captureResult,
        array $extraArgs = [],
        string $resultVar = '$__result'
    ): array {
        $args = $this->renderStatementArgs($mapper, $statement, $resultMap, $entityVar, $extraArgs);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $statement->getId();
        if ($captureResult) {
            return ["{$resultVar} = {$targetExpr}->{$method}({$argsList});"];
        }
        return ["{$targetExpr}->{$method}({$argsList});"];
    }

    /**
     * @return string[]
     */
    private function renderOptimisticLockCheck(string $entityVar, StatementIr $statement): array
    {
        $idLiteral = var_export($statement->getId(), true);
        return [
            '$__count = (int)($__result[\'rowCount\'] ?? 0);',
            'if ($__count === 0) {',
            "    throw new \\Archetype\\Mapper\\OptimisticLockException('Optimistic lock failed for ' . {$entityVar}::class . ' in {$idLiteral}');",
            '}',
        ];
    }

    /**
     * @return string[]
     */
    private function renderRelationStatementCall(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        [$args, ] = $this->relationStatementArgs($mapper, $statement, $ownerMap, $ownerVar, $childMap, $childVar);
        $argsList = $this->context->renderArgsListFromStrings($args);
        $method = $statement->getId();
        return ["\$this->{$method}({$argsList});"];
    }

    /**
     * @return array{0:string[],1:bool}
     */
    private function relationStatementArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        [$specs, $needsChild] = $this->relationStatementArgSpecs(
            $mapper,
            $statement,
            $ownerMap,
            $ownerVar,
            $childMap,
            $childVar
        );
        $args = [];
        foreach ($specs as $spec) {
            $args[] = $spec['expr'];
        }
        return [$args, $needsChild];
    }

    /**
     * @return array{0:array<int,array{expr:string,needsChild:bool}>,1:bool}
     */
    private function relationStatementArgSpecs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $ownerMap,
        string $ownerVar,
        ?ResultMapIr $childMap,
        ?string $childVar
    ): array {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            throw new \RuntimeException(
                "CRUD graph requires interface method for statement '{$statement->getId()}'"
            );
        }
        $paramOrder = $this->context->orderedParams($statement);
        $ownerClass = $this->normalizeClassName($ownerMap->getType());
        $childClass = $childMap !== null ? $this->normalizeClassName($childMap->getType()) : null;
        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramTypes[$param->getName()] = $param->getType();
        }

        $ownerParam = null;
        $childParam = null;
        foreach ($paramOrder as $name) {
            $type = $paramTypes[$name] ?? null;
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $this->normalizeClassName($type->getName());
                if ($typeName === $ownerClass) {
                    if ($ownerParam !== null) {
                        throw new \RuntimeException(
                            "Multiple owner params in statement '{$statement->getId()}'"
                        );
                    }
                    $ownerParam = $name;
                    continue;
                }
                if ($childClass !== null && $typeName === $childClass) {
                    if ($childParam !== null) {
                        throw new \RuntimeException(
                            "Multiple child params in statement '{$statement->getId()}'"
                        );
                    }
                    $childParam = $name;
                    continue;
                }
                throw new \RuntimeException(
                    "Unsupported param type '{$type->getName()}' in statement '{$statement->getId()}'"
                );
            }
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnMap($mapper, $writeMap);
        $writeMapTarget = null;
        $writeMapAmbiguous = false;
        if ($writeMap !== null) {
            $writeMapType = $this->normalizeClassName($writeMap->getType());
            $ownerMatch = $writeMapType === $ownerClass;
            $childMatch = $childClass !== null && $writeMapType === $childClass;
            if ($ownerMatch && $childMatch) {
                $writeParam = $statement->getWriteParam();
                if ($writeParam === $ownerParam) {
                    $writeMapTarget = 'owner';
                } elseif ($writeParam === $childParam) {
                    $writeMapTarget = 'child';
                }
                if ($writeMapTarget === null) {
                    $writeMapAmbiguous = true;
                }
            } elseif ($ownerMatch) {
                $writeMapTarget = 'owner';
            } elseif ($childMatch) {
                $writeMapTarget = 'child';
            }
        }

        $ownerFields = $this->resultMapFieldProperties($ownerMap);
        $childFields = $childMap !== null ? $this->resultMapFieldProperties($childMap) : [];
        $args = [];
        $needsChild = false;
        foreach ($paramOrder as $name) {
            if ($name === $ownerParam) {
                $args[] = ['expr' => $ownerVar, 'needsChild' => false];
                continue;
            }
            if ($name === $childParam) {
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = ['expr' => $childVar, 'needsChild' => true];
                $needsChild = true;
                continue;
            }
            $inOwner = isset($ownerFields[$name]);
            $inChild = $childMap !== null && isset($childFields[$name]);
            if ($inOwner && $inChild) {
                if ($writeMapTarget !== null && isset($writeMapColumns[$name])) {
                    $prop = $writeMapColumns[$name];
                    if ($writeMapTarget === 'owner') {
                        $args[] = [
                            'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $prop),
                            'needsChild' => false,
                        ];
                        continue;
                    }
                    if ($childVar === null) {
                        throw new \RuntimeException(
                            "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                        );
                    }
                    $args[] = [
                        'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $prop),
                        'needsChild' => true,
                    ];
                    $needsChild = true;
                    continue;
                }
                if ($writeMapAmbiguous && isset($writeMapColumns[$name])) {
                    throw new \RuntimeException(
                        "writeMap '{$writeMap->getId()}' is ambiguous for statement '{$statement->getId()}'"
                    );
                }
                throw new \RuntimeException(
                    "Ambiguous param '{$name}' for statement '{$statement->getId()}'"
                );
            }
            if ($inOwner) {
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $name),
                    'needsChild' => false,
                ];
                continue;
            }
            if ($inChild) {
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $name),
                    'needsChild' => true,
                ];
                $needsChild = true;
                continue;
            }
            if ($writeMapTarget !== null && isset($writeMapColumns[$name])) {
                $prop = $writeMapColumns[$name];
                if ($writeMapTarget === 'owner') {
                    $args[] = [
                        'expr' => $this->renderReadExpr($mapper, $ownerMap, $ownerVar, $prop),
                        'needsChild' => false,
                    ];
                    continue;
                }
                if ($childVar === null) {
                    throw new \RuntimeException(
                        "Detach statement '{$statement->getId()}' requires child parameter '{$name}'"
                    );
                }
                $args[] = [
                    'expr' => $this->renderReadExpr($mapper, $childMap, $childVar, $prop),
                    'needsChild' => true,
                ];
                $needsChild = true;
                continue;
            }
            if ($writeMapAmbiguous && isset($writeMapColumns[$name])) {
                throw new \RuntimeException(
                    "writeMap '{$writeMap->getId()}' is ambiguous for statement '{$statement->getId()}'"
                );
            }
            throw new \RuntimeException(
                "Cannot map param '{$name}' for statement '{$statement->getId()}'"
            );
        }
        return [$args, $needsChild];
    }

    /**
     * @param array<int,array{expr:string,needsChild:bool}> $specs
     * @return array{0:string[],1:string[]}
     */
    private function splitRelationArgSpecs(array $specs, int $counter): array
    {
        $setup = [];
        $args = [];
        $index = 0;
        foreach ($specs as $spec) {
            if ($spec['needsChild']) {
                $args[] = $spec['expr'];
                continue;
            }
            $var = '$__arg' . $counter . '_' . $index;
            $index++;
            $setup[] = "{$var} = {$spec['expr']};";
            $args[] = $var;
        }
        return [$setup, $args];
    }

    /**
     * @return string[]
     */
    private function renderStatementArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        array $extraArgs = []
    ): array {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            throw new \RuntimeException(
                "CRUD graph requires interface method for statement '{$statement->getId()}'"
            );
        }
        $paramOrder = $this->context->orderedParams($statement);
        $entityClass = $this->normalizeClassName($resultMap->getType());
        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramTypes[$param->getName()] = $param->getType();
        }

        $entityParam = null;
        foreach ($paramOrder as $name) {
            $type = $paramTypes[$name] ?? null;
            if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $typeName = $this->normalizeClassName($type->getName());
                if ($typeName === $entityClass) {
                    if ($entityParam !== null) {
                        throw new \RuntimeException(
                            "Multiple entity params in statement '{$statement->getId()}'"
                        );
                    }
                    $entityParam = $name;
                } else {
                    throw new \RuntimeException(
                        "Unsupported param type '{$type->getName()}' in statement '{$statement->getId()}'"
                    );
                }
            }
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnMap($mapper, $writeMap);
        $writeMapMatches = false;
        if ($writeMap !== null) {
            $writeMapMatches = $this->normalizeClassName($writeMap->getType()) === $entityClass;
        }

        $fieldProps = $this->resultMapFieldProperties($resultMap);
        $args = [];
        foreach ($paramOrder as $name) {
            if (array_key_exists($name, $extraArgs)) {
                $args[] = $extraArgs[$name];
                continue;
            }
            if ($name === $entityParam) {
                $args[] = $entityVar;
                continue;
            }
            if (isset($fieldProps[$name])) {
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $name);
                continue;
            }
            if ($writeMapMatches && isset($writeMapColumns[$name])) {
                $prop = $writeMapColumns[$name];
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $prop);
                continue;
            }
            throw new \RuntimeException(
                "Cannot map param '{$name}' for statement '{$statement->getId()}'"
            );
        }
        return $args;
    }

    private function statementHasParam(StatementIr $statement, string $name): bool
    {
        return in_array($name, $this->context->orderedParams($statement), true);
    }

    private function renderDefaultUpdateFields(MapperIr $mapper, StatementIr $statement, ResultMapIr $resultMap): string
    {
        $properties = [];
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap !== null) {
            foreach ($writeMap->getFields() as $field) {
                $write = $field->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $properties[$field->getProperty()] = true;
            }
            foreach ($writeMap->getEmbeddables() as $embeddable) {
                $write = $embeddable->getWrite();
                if ($write !== WriteFieldIr::WRITE_UPDATE && $write !== WriteFieldIr::WRITE_BOTH) {
                    continue;
                }
                $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                if ($embeddableMap === null) {
                    continue;
                }
                $prefix = $embeddable->getColumnPrefix() ?? '';
                foreach ($embeddableMap->getFields() as $field) {
                    $column = $prefix . $field->getColumn();
                    $properties[$column] = true;
                }
            }
        } else {
            foreach ($resultMap->getFields() as $field) {
                if ($field->getKind() === FieldMapIr::KIND_ID) {
                    continue;
                }
                $properties[$field->getProperty()] = true;
            }
        }
        $versionProperty = $statement->getVersionProperty();
        if ($statement->isOptimisticLock() && $versionProperty !== null) {
            $properties[$versionProperty] = true;
        }
        if ($properties === []) {
            return '[]';
        }
        $items = [];
        foreach (array_keys($properties) as $property) {
            $items[] = var_export($property, true) . ' => true';
        }
        return '[' . implode(', ', $items) . ']';
    }

    private function renderReadExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        if (str_contains($property, '.')) {
            [$root, $child] = explode('.', $property, 2);
            $embeddable = $resultMap->findEmbeddable($root);
            if ($embeddable === null) {
                throw new \RuntimeException("Unknown embeddable '{$root}' in resultMap '{$resultMap->getId()}'");
            }
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                throw new \RuntimeException("Unknown embeddableMap '{$embeddable->getMapId()}'");
            }
            $rootExpr = $this->renderReadExprSingle($mapper, $resultMap, $entityVar, $root);
            $tempVar = '$__emb' . $this->embeddableCounter++;
            $childExpr = $this->renderEmbeddableReadExpr($mapper, $embeddableMap, $tempVar, $child);
            return "(($tempVar = {$rootExpr}) === null ? null : {$childExpr})";
        }
        return $this->renderReadExprSingle($mapper, $resultMap, $entityVar, $property);
    }

    private function renderReadExprSingle(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property
    ): string {
        $field = $this->findField($resultMap, $property);
        $access = $field?->getReadAccess()
            ?? $resultMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$entityVar}->{$method}()";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$propExpr})";
    }

    private function renderEmbeddableReadExpr(
        MapperIr $mapper,
        EmbeddableMapIr $embeddableMap,
        string $entityVar,
        string $property
    ): string {
        $field = $this->findEmbeddableField($embeddableMap, $property);
        $access = $field?->getReadAccess()
            ?? $embeddableMap->getReadAccess()
            ?? $mapper->getReadAccess();
        if ($access === 'getter') {
            $method = $this->context->getterName($property, $field?->getGetter());
            return "{$entityVar}->{$method}()";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::readKey({$entityVar}, {$propExpr})";
    }

    private function renderSnapshotReadExpr(string $property, string $column, string $snapshotVar): ?string
    {
        $candidates = [];
        if ($property !== '' && !str_contains($property, '.')) {
            $candidates[] = $property;
        }
        if ($column !== '' && !in_array($column, $candidates, true)) {
            $candidates[] = $column;
        }
        if ($candidates === []) {
            return null;
        }

        $expr = 'null';
        for ($idx = count($candidates) - 1; $idx >= 0; $idx--) {
            $keyExpr = var_export($candidates[$idx], true);
            $expr = "(is_array({$snapshotVar}) && array_key_exists({$keyExpr}, {$snapshotVar}) ? {$snapshotVar}[{$keyExpr}] : {$expr})";
        }

        return $expr;
    }

    private function renderAssignLine(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $property,
        string $valueExpr
    ): string {
        $field = $this->findField($resultMap, $property);
        $access = $field?->getWriteAccess()
            ?? $resultMap->getWriteAccess()
            ?? $mapper->getWriteAccess();
        if ($access === 'setter') {
            $method = $this->context->setterName($property, $field?->getSetter());
            return "{$entityVar}->{$method}({$valueExpr});";
        }
        $propExpr = var_export($property, true);
        return "\\Archetype\\Codegen\\Runtime\\MapperHelper::assignKey({$entityVar}, {$propExpr}, {$valueExpr});";
    }

    /**
     * @return string[]|null
     */
    private function renderIdentityKeyLines(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar
    ): ?array {
        $idColumns = $this->context->resultMapIdColumns($resultMap);
        if ($idColumns === []) {
            return null;
        }
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        $lines = [];
        $checks = [];
        $parts = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            $valueVar = '$__keyPart' . $idx;
            if ($property === null) {
                $lines[] = "{$valueVar} = null;";
            } else {
                $readExpr = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
                $lines[] = "{$valueVar} = {$readExpr};";
            }
            $checks[] = "{$valueVar} !== null && {$valueVar} !== '' && {$valueVar} !== 0";
            $parts[] = "(string){$valueVar}";
        }
        $checkExpr = implode(' && ', $checks);
        $concatExpr = implode(" . '|' . ", $parts);
        $lines[] = "\$__key = ({$checkExpr}) ? ({$concatExpr}) : null;";
        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderEntityCacheSyncAfterWrite(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        string $keyExpr,
        ?string $writeClient
    ): array {
        $identityTypeLiteral = $this->context->identityTypeLiteral($resultMap);
        $usage = $resultMap->getCacheUsage();
        $setup = [];
        $action = ["\$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});"];
        $captureVars = [$keyExpr];

        if ($usage === ResultMapIr::CACHE_USAGE_READ_WRITE) {
            $refreshPlan = $this->resolveEntityCacheRefreshPlan($mapper, $resultMap, $entityVar);
            if ($refreshPlan !== null) {
                $argVars = [];
                foreach ($refreshPlan['args'] as $idx => $argExpr) {
                    $argVar = '$__cacheArg' . $idx;
                    $setup[] = "{$argVar} = {$argExpr};";
                    $argVars[] = $argVar;
                }
                $argsList = $this->context->renderArgsListFromStrings($argVars);
                $methodName = $refreshPlan['statement']->getId();
                $action = [
                    'try {',
                    "    \$__cacheRefreshRows = \$this->dataAccess->{$methodName}({$argsList});",
                    '    $__cacheRefreshRow = is_array($__cacheRefreshRows) ? ($__cacheRefreshRows[0] ?? null) : null;',
                    '    if (is_array($__cacheRefreshRow)) {',
                    "        \$this->l2EntityCacheStoreRow({$identityTypeLiteral}, {$keyExpr}, \$__cacheRefreshRow);",
                    '    } else {',
                    "        \$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});",
                    '    }',
                    '} catch (\\Throwable) {',
                    "    \$this->l2EntityCacheEvict({$identityTypeLiteral}, {$keyExpr});",
                    '}',
                ];
                $captureVars = array_merge($captureVars, $argVars);
            }
        }

        return $this->l2CacheSyncRenderer->renderSyncAction($setup, $action, $captureVars, $writeClient);
    }

    /**
     * @return string[]
     */
    private function renderCollectionCacheSyncAfterWrite(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ?string $writeClient,
        ?string $entityVar = null,
        bool $useKeyEviction = false,
        ?string $entitySnapshotVar = null,
        ?string $fieldsVar = null,
        ?string $mutationKind = null
    ): array {
        [$setup, $action] = $this->renderCollectionCacheSyncAfterWriteParts(
            $mapper,
            $resultMap,
            $writeClient,
            $entityVar,
            $useKeyEviction,
            $entitySnapshotVar,
            $fieldsVar,
            $mutationKind
        );

        return array_merge($setup, $action);
    }

    /**
     * @return array{0:string[],1:string[]}
     */
    private function renderCollectionCacheSyncAfterWriteParts(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        ?string $writeClient,
        ?string $entityVar = null,
        bool $useKeyEviction = false,
        ?string $entitySnapshotVar = null,
        ?string $fieldsVar = null,
        ?string $mutationKind = null
    ): array {
        $normalizedType = ltrim($resultMap->getType(), '\\');
        $ownerRelations = $this->collectionCachePlanner->buildOwnerRelationIdsByType($mapper);
        $targetRelations = $this->collectionCachePlanner->buildTargetRelationIdsByType($mapper);

        $setup = [];
        $action = [];
        $captureVars = [];

        if (($ownerRelations[$normalizedType] ?? []) !== []) {
            if ($entityVar !== null && $useKeyEviction) {
                [$ownerSetup, $ownerAction, $ownerCaptureVars] = $this->renderCollectionCacheOwnerEvictionActions(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $entitySnapshotVar,
                    $fieldsVar
                );
                $setup = array_merge($setup, $ownerSetup);
                $action = array_merge($action, $ownerAction);
                $captureVars = array_merge($captureVars, $ownerCaptureVars);
            } else {
                throw new \RuntimeException(
                    "Cached collection owner type '{$normalizedType}' requires deterministic write-graph key eviction context."
                );
            }
        }

        if (($targetRelations[$normalizedType] ?? []) !== []) {
            if ($entityVar !== null && $useKeyEviction) {
                [$targetSetup, $targetAction, $targetCaptureVars] = $this->renderCollectionCacheTargetEvictionActions(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $entitySnapshotVar,
                    $fieldsVar,
                    $mutationKind
                );
                $setup = array_merge($setup, $targetSetup);
                $action = array_merge($action, $targetAction);
                $captureVars = array_merge($captureVars, $targetCaptureVars);
            } else {
                throw new \RuntimeException(
                    "Cached collection target type '{$normalizedType}' requires deterministic write-graph key eviction context."
                );
            }
        }

        if ($action === []) {
            return [[], []];
        }

        $captureVars = array_values(array_unique($captureVars));
        return [
            $setup,
            $this->l2CacheSyncRenderer->renderSyncAction([], $action, $captureVars, $writeClient),
        ];
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderCollectionCacheOwnerEvictionActions(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        ?string $ownerSnapshotVar = null,
        ?string $fieldsVar = null
    ): array {
        $normalizedType = ltrim($resultMap->getType(), '\\');
        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 0;

        if ($ownerSnapshotVar !== null) {
            $captureVars[] = $ownerSnapshotVar;
        }

        foreach ($this->collectionCachePlanner->buildRelationConfigs($mapper) as $relationId => $config) {
            if (($config['ownerType'] ?? null) !== $normalizedType) {
                continue;
            }

            $counter++;
            $relationIdLiteral = var_export($relationId, true);
            $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
            $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
            $ownerProperties = $config['ownerProperties'] ?? null;
            $ownerLookup = is_array($config['ownerLookup'] ?? null) ? $config['ownerLookup'] : null;
            if ($paramOrder === [] || !is_array($ownerProperties) || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'write-graph owner relation config');
            }
            $currentKeyStableExpr = $this->renderOwnerCollectionCurrentKeyStableExpr(
                $mapper,
                $resultMap,
                $paramOrder,
                $paramColumns,
                $ownerProperties,
                $fieldsVar
            );

            $argVars = [];
            $oldArgVars = [];
            $invalid = false;
            $whereOldResolved = $ownerSnapshotVar !== null
                ? $this->resolveWriteGraphWhereOldArgVars(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $paramOrder,
                    $paramColumns,
                    $ownerProperties,
                    $counter,
                    '$__colCacheOwnerWhereArg'
                )
                : null;
            $lookupOldResolved = $ownerSnapshotVar !== null
                ? $this->resolveWriteGraphLookupOldArgVars(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $ownerLookup,
                    $paramOrder,
                    $paramColumns,
                    $ownerProperties,
                    $counter
                )
                : null;
            foreach ($paramOrder as $idx => $paramName) {
                $property = $ownerProperties[$paramName] ?? null;
                if (!is_string($property) || $property === '') {
                    $invalid = true;
                    break;
                }

                $argVar = '$__colCacheArg' . $counter . '_' . $idx;
                $setup[] = "{$argVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $property) . ';';
                $captureVars[] = $argVar;
                $argVars[$paramName] = $argVar;

                if ($ownerSnapshotVar !== null) {
                    $column = $paramColumns[$paramName] ?? null;
                    if (!is_string($column) || $column === '') {
                        $invalid = true;
                        break;
                    }
                    $snapshotExpr = $this->renderSnapshotReadExpr($property, $column, $ownerSnapshotVar);
                    if ($snapshotExpr === null) {
                        $invalid = true;
                        break;
                    }
                    $oldArgVar = '$__colCacheOldArg' . $counter . '_' . $idx;
                    $setup[] = "{$oldArgVar} = {$snapshotExpr};";
                    $captureVars[] = $oldArgVar;
                    $oldArgVars[$paramName] = $oldArgVar;
                }
            }

            if ($invalid) {
                $this->failCollectionCacheMutation($relationId, 'write-graph owner key materialization');
            }

            if ($ownerSnapshotVar === null) {
                $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral));
                $action = array_merge(
                    $action,
                    $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $argVars,
                        $counter
                    )
                );
                continue;
            }

            $action[] = "if (!is_array({$ownerSnapshotVar})) {";
            if ($whereOldResolved !== null) {
                [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                $setup = array_merge($setup, $whereOldSetup);
                $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $whereOldArgVars,
                    $counter,
                    4
                ) as $line) {
                    $action[] = $line;
                }
            } elseif ($lookupOldResolved !== null) {
                [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                $setup = array_merge($setup, $lookupOldSetup);
                $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $lookupOldArgVars,
                    $counter,
                    4
                ) as $line) {
                    $action[] = $line;
                }
            } else {
                $setup = array_merge(
                    $setup,
                    $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral, $ownerSnapshotVar)
                );
                foreach ($this->renderOwnerCollectionSnapshotMissFallbackAction(
                    $currentKeyStableExpr,
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $counter,
                    4
                ) as $line) {
                    $action[] = $line;
                }
            }
            $action[] = '} else {';
            foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                $relationIdLiteral,
                $paramOrder,
                $argVars,
                $oldArgVars,
                $counter,
                4
            ) as $line) {
                $action[] = $line;
            }
            $action[] = '}';
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string> $ownerProperties
     */
    private function renderOwnerCollectionCurrentKeyStableExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        array $ownerProperties,
        ?string $fieldsVar
    ): ?string {
        $updateIds = $resultMap->getUpdateIds();
        if ($updateIds === []) {
            return null;
        }

        $exprs = [];
        foreach ($updateIds as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
            if (!$statement->isDynamic()) {
                if ($this->statementMutatesCollectionKey($mapper, $statement, $resultMap, $paramColumns, $ownerProperties)) {
                    return null;
                }
                continue;
            }

            if ($fieldsVar === null || !$this->statementHasParam($statement, 'fields')) {
                return null;
            }

            $guardExpr = $this->renderCollectionFieldsGuardExpr(
                $paramOrder,
                $paramColumns,
                $ownerProperties,
                $fieldsVar
            );
            if ($guardExpr === null) {
                return null;
            }
            $exprs[$guardExpr] = true;
        }

        if ($exprs === []) {
            return 'true';
        }

        return implode(' && ', array_keys($exprs));
    }

    /**
     * @return array{0:string[],1:string[],2:string[]}
     */
    private function renderCollectionCacheTargetEvictionActions(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        ?string $entitySnapshotVar = null,
        ?string $fieldsVar = null,
        ?string $mutationKind = null
    ): array {
        $normalizedType = ltrim($resultMap->getType(), '\\');
        $setup = [];
        $action = [];
        $captureVars = [];
        $counter = 1000;

        if ($entitySnapshotVar !== null) {
            $captureVars[] = $entitySnapshotVar;
        }

        foreach ($this->collectionCachePlanner->buildRelationConfigs($mapper) as $relationId => $config) {
            if (($config['targetType'] ?? null) !== $normalizedType) {
                continue;
            }

            $counter++;
            $relationIdLiteral = var_export($relationId, true);
            $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
            $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
            $targetProperties = $config['targetProperties'] ?? null;
            $targetLookup = is_array($config['targetLookup'] ?? null) ? $config['targetLookup'] : null;
            if ($paramOrder === [] || !is_array($targetProperties) || count($paramColumns) !== count($paramOrder)) {
                $this->failCollectionCacheMutation($relationId, 'write-graph target relation config');
            }
            $currentKeyStableExpr = $this->renderTargetCollectionCurrentKeyStableExpr(
                $mapper,
                $resultMap,
                $paramOrder,
                $paramColumns,
                $targetProperties,
                $fieldsVar
            );
            $whereOldResolved = null;
            $lookupOldResolved = null;
            if ($entitySnapshotVar !== null) {
                $whereOldResolved = $this->resolveWriteGraphWhereOldArgVars(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $paramOrder,
                    $paramColumns,
                    $targetProperties,
                    $counter,
                    '$__colCacheTargetWhereArg'
                );
                $lookupOldResolved = $this->resolveWriteGraphLookupOldArgVars(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $targetLookup,
                    $paramOrder,
                    $paramColumns,
                    $targetProperties,
                    $counter
                );
            } elseif ($mutationKind === StatementIr::KIND_DELETE) {
                $lookupOldResolved = $this->resolveWriteGraphLookupOldArgVars(
                    $mapper,
                    $resultMap,
                    $entityVar,
                    $targetLookup,
                    $paramOrder,
                    $paramColumns,
                    $targetProperties,
                    $counter
                );
            }

            $argVars = [];
            $oldArgVars = [];
            $invalid = false;
            foreach ($paramOrder as $idx => $paramName) {
                $property = $targetProperties[$paramName] ?? null;
                if (!is_string($property) || $property === '') {
                    $invalid = true;
                    break;
                }

                $argVar = '$__colCacheTargetArg' . $counter . '_' . $idx;
                $setup[] = "{$argVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $property) . ';';
                $captureVars[] = $argVar;
                $argVars[$paramName] = $argVar;

                if ($entitySnapshotVar !== null) {
                    $column = $paramColumns[$paramName] ?? null;
                    if (!is_string($column) || $column === '') {
                        $invalid = true;
                        break;
                    }
                    $snapshotExpr = $this->renderSnapshotReadExpr($property, $column, $entitySnapshotVar);
                    if ($snapshotExpr === null) {
                        $invalid = true;
                        break;
                    }
                    $oldArgVar = '$__colCacheTargetOldArg' . $counter . '_' . $idx;
                    $setup[] = "{$oldArgVar} = {$snapshotExpr};";
                    $captureVars[] = $oldArgVar;
                    $oldArgVars[$paramName] = $oldArgVar;
                }
            }

            if ($invalid) {
                $this->failCollectionCacheMutation($relationId, 'write-graph target key materialization');
            }

            if ($entitySnapshotVar === null) {
                if ($mutationKind === StatementIr::KIND_DELETE && $lookupOldResolved !== null) {
                    [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                    $setup = array_merge($setup, $lookupOldSetup);
                    $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                    $action = array_merge(
                        $action,
                        $this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                            $relationIdLiteral,
                            $paramOrder,
                            $argVars,
                            $lookupOldArgVars,
                            $counter
                        )
                    );
                    continue;
                }
                $setup = array_merge($setup, $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral));
                $action = array_merge(
                    $action,
                    $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                        $relationIdLiteral,
                        $paramOrder,
                        $argVars,
                        $counter
                    )
                );
                continue;
            }

            $action[] = "if (!is_array({$entitySnapshotVar})) {";
            if ($whereOldResolved !== null) {
                [$whereOldSetup, $whereOldArgVars, $whereOldCaptureVars] = $whereOldResolved;
                $setup = array_merge($setup, $whereOldSetup);
                $captureVars = array_merge($captureVars, $whereOldCaptureVars);
                foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $whereOldArgVars,
                    $counter,
                    4
                ) as $line) {
                    $action[] = $line;
                }
            } elseif ($lookupOldResolved !== null) {
                [$lookupOldSetup, $lookupOldArgVars, $lookupOldCaptureVars] = $lookupOldResolved;
                $setup = array_merge($setup, $lookupOldSetup);
                $captureVars = array_merge($captureVars, $lookupOldCaptureVars);
                foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $lookupOldArgVars,
                    $counter,
                    4
                ) as $line) {
                    $action[] = $line;
                }
            } else {
                $setup = array_merge(
                    $setup,
                    $this->renderDynamicFieldsMutationGuardSetup($currentKeyStableExpr, $relationIdLiteral, $entitySnapshotVar)
                );
                foreach ($this->renderTargetCollectionSnapshotMissFallbackAction(
                    $currentKeyStableExpr,
                    $relationIdLiteral,
                    $paramOrder,
                    $argVars,
                    $counter,
                    4
                ) as $line) {
                    $action[] = $line;
                }
            }
            $action[] = '} else {';
            foreach ($this->l2CacheSyncRenderer->renderCollectionCacheDualKeyEvictAction(
                $relationIdLiteral,
                $paramOrder,
                $argVars,
                $oldArgVars,
                $counter,
                4
            ) as $line) {
                $action[] = $line;
            }
            $action[] = '}';
        }

        return [$setup, $action, $captureVars];
    }

    /**
     * @param array{
     *   statementId:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>
     * }|null $targetLookup
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveWriteGraphLookupOldArgVars(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        ?array $targetLookup,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        int $counter
    ): ?array {
        if ($targetLookup === null) {
            return null;
        }

        $lookupStatementId = is_string($targetLookup['statementId'] ?? null) ? $targetLookup['statementId'] : '';
        $lookupParamOrder = is_array($targetLookup['paramOrder'] ?? null) ? $targetLookup['paramOrder'] : [];
        $lookupParamColumns = is_array($targetLookup['paramColumns'] ?? null) ? $targetLookup['paramColumns'] : [];
        if ($lookupStatementId === '' || $lookupParamOrder === [] || $lookupParamColumns === []) {
            return null;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        $columnToProperty = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }
            $columnToProperty[$column] = $property;
        }

        $setup = [];
        $captureVars = [];
        $lookupArgVars = [];

        foreach ($lookupParamOrder as $idx => $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return null;
            }

            $property = $columnToProperty[$idColumn] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $lookupArgVar = '$__targetLookupArg' . $counter . '_' . $idx;
            $setup[] = "{$lookupArgVar} = " . $this->renderReadExpr($mapper, $resultMap, $entityVar, $property) . ';';
            $captureVars[] = $lookupArgVar;
            $lookupArgVars[] = $lookupArgVar;
        }

        $lookupHasNullVar = '$__targetLookupHasNull' . $counter;
        $lookupRowsVar = '$__targetLookupRows' . $counter;
        $lookupRowVar = '$__targetLookupRow' . $counter;
        $setup[] = "{$lookupHasNullVar} = false;";
        foreach ($lookupArgVars as $lookupArgVar) {
            $setup[] = "if ({$lookupArgVar} === null) {";
            $setup[] = "    {$lookupHasNullVar} = true;";
            $setup[] = '}';
        }
        $setup[] = "{$lookupRowVar} = null;";
        $setup[] = "if (!{$lookupHasNullVar}) {";
        $setup[] = "    {$lookupRowsVar} = \$this->dataAccess->{$lookupStatementId}(" . implode(', ', $lookupArgVars) . ');';
        $setup[] = "    {$lookupRowVar} = is_array({$lookupRowsVar}) ? ({$lookupRowsVar}[0] ?? null) : null;";
        $setup[] = '}';

        $argVars = [];
        foreach ($paramOrder as $idx => $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $argVar = '$__colCacheTargetLookupOldArg' . $counter . '_' . $idx;
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $setup[] = "{$argVar} = " . $this->renderLookupRowValueExpr(
                $mapper,
                $resultMap,
                $lookupRowVar,
                $column,
                is_string($property) ? $property : null
            ) . ';';
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    private function renderLookupRowValueExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $lookupRowVar,
        string $column,
        ?string $property = null
    ): string {
        $candidates = CollectionKeyColumnCandidates::forProperty(
            $mapper,
            $resultMap,
            $column,
            $property,
            $this->writeGraphWriteMapColumnsForResultMap($mapper, $resultMap)
        );
        $expr = 'null';
        foreach (array_reverse($candidates) as $candidate) {
            $candidateLiteral = var_export($candidate, true);
            $expr = "is_array({$lookupRowVar}) && array_key_exists({$candidateLiteral}, {$lookupRowVar}) ? {$lookupRowVar}[{$candidateLiteral}] : ({$expr})";
        }

        return $expr;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @return array{0:string[],1:array<string, string>,2:string[]}|null
     */
    private function resolveWriteGraphWhereOldArgVars(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        int $counter,
        string $varPrefix = '$__colCacheTargetWhereArg'
    ): ?array {
        $updateIds = $resultMap->getUpdateIds();
        if ($updateIds === []) {
            return null;
        }

        $setup = [];
        $argVars = [];
        $captureVars = [];

        foreach ($paramOrder as $idx => $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $exprs = [];
            foreach ($updateIds as $updateId) {
                $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
                foreach ($this->findWhereParamTokens($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
                    if (is_string($property) && $property !== '' && $this->isCurrentPropertyWhereToken($token, $property)) {
                        continue;
                    }
                    $expr = $this->resolveEntityWhereTokenExpr($mapper, $statement, $resultMap, $entityVar, $token);
                    if ($expr !== null) {
                        $exprs[$expr] = true;
                    }
                }
            }

            if ($exprs === [] || count($exprs) !== 1) {
                return null;
            }

            $expr = array_key_first($exprs);
            $argVar = $varPrefix . $counter . '_' . $idx;
            $setup[] = "{$argVar} = {$expr};";
            $captureVars[] = $argVar;
            $argVars[$paramName] = $argVar;
        }

        return [$setup, $argVars, $captureVars];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string> $targetProperties
     */
    private function renderTargetCollectionCurrentKeyStableExpr(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        array $targetProperties,
        ?string $fieldsVar
    ): ?string {
        $updateIds = $resultMap->getUpdateIds();
        if ($updateIds === []) {
            return null;
        }

        $exprs = [];
        foreach ($updateIds as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
            if (!$statement->isDynamic()) {
                if ($this->statementMutatesCollectionKey($mapper, $statement, $resultMap, $paramColumns, $targetProperties)) {
                    return null;
                }
                continue;
            }

            if ($fieldsVar === null || !$this->statementHasParam($statement, 'fields')) {
                return null;
            }

            $guardExpr = $this->renderCollectionFieldsGuardExpr(
                $paramOrder,
                $paramColumns,
                $targetProperties,
                $fieldsVar
            );
            if ($guardExpr === null) {
                return null;
            }
            $exprs[$guardExpr] = true;
        }

        if ($exprs === []) {
            return 'true';
        }

        return implode(' && ', array_keys($exprs));
    }

    /**
     * @param array<string, string> $paramColumns
     */
    private function statementMutatesCollectionKey(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramColumns,
        ?array $properties = null
    ): bool
    {
        return CollectionKeyMutationDetector::statementMutates(
            $statement,
            $paramColumns,
            $properties,
            $this->writeMapColumnsForResultMap($mapper, $statement, $resultMap)
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string> $properties
     */
    private function renderCollectionFieldsGuardExpr(
        array $paramOrder,
        array $paramColumns,
        array $properties,
        string $fieldsVar
    ): ?string {
        $names = [];
        foreach ($paramOrder as $paramName) {
            $names[$paramName] = true;

            $column = $paramColumns[$paramName] ?? null;
            if (is_string($column) && $column !== '') {
                $names[$column] = true;
            }

            $property = $properties[$paramName] ?? null;
            if (is_string($property) && $property !== '') {
                $names[$property] = true;
            }
        }

        if ($names === []) {
            return null;
        }

        return implode(' && ', array_map(
            static fn(string $name): string => '!array_key_exists(' . var_export($name, true) . ', ' . $fieldsVar . ')',
            array_keys($names)
        ));
    }

    private function resolveEntityWhereTokenExpr(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $entityVar,
        string $token
    ): ?string {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            return null;
        }

        $entityParam = null;
        $entityClass = $this->normalizeClassName($resultMap->getType());
        foreach ($method->getParameters() as $param) {
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                continue;
            }
            if ($this->normalizeClassName($type->getName()) !== $entityClass) {
                continue;
            }
            $entityParam = $param->getName();
            break;
        }
        if ($entityParam === null) {
            return null;
        }

        $root = $this->context->rootParamName($token);
        if ($root === $token) {
            if ($this->findField($resultMap, $token) !== null) {
                return $this->renderReadExpr($mapper, $resultMap, $entityVar, $token);
            }

            $writeMap = $this->resolveWriteMap($mapper, $statement);
            if ($writeMap === null || $this->normalizeClassName($writeMap->getType()) !== $entityClass) {
                return null;
            }

            $writeMapColumns = $this->writeMapColumnMap($mapper, $writeMap);
            $property = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $token);
            if (!is_string($property) || $property === '') {
                return null;
            }

            return $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
        }

        if ($root !== $entityParam) {
            return null;
        }

        $property = substr($token, strlen($root) + 1);
        if ($property === '') {
            return null;
        }

        $property = ResultMapTokenPropertyResolver::normalizeOrOriginal(
            $resultMap,
            $this->writeMapColumnMap($mapper, $this->resolveWriteMap($mapper, $statement)),
            $property
        );
        if ($property === null) {
            return null;
        }

        return $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
    }

    /**
     * @return string[]
     */
    private function findWhereParamTokens(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $column,
        ?string $property = null
    ): array
    {
        $where = StatementPatternSql::extractWhereClause($statement);
        if ($where === null) {
            return [];
        }

        $tokens = [];
        foreach ($this->whereTokenCandidates($mapper, $statement, $resultMap, $column, $property) as $candidate) {
            $pattern = '/\b' . preg_quote($candidate, '/') . '\b\s*=\s*(?:#\{([^}]+)\}|:([A-Za-z_][A-Za-z0-9_.]*))/i';
            if (preg_match_all($pattern, $where, $matches, \PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($matches as $match) {
                $token = $match[1] !== '' ? $match[1] : ($match[2] ?? '');
                if ($token === '' || isset($tokens[$token])) {
                    continue;
                }
                $tokens[$token] = true;
            }
        }

        return array_keys($tokens);
    }

    /**
     * @return string[]
     */
    private function whereTokenCandidates(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $column,
        ?string $property = null
    ): array
    {
        $candidates = [];
        foreach ([$column, $property] as $candidate) {
            if (!is_string($candidate) || $candidate === '') {
                continue;
            }
            $candidates[$candidate] = true;
            if (str_contains($candidate, '.')) {
                $tail = substr($candidate, strrpos($candidate, '.') + 1);
                if ($tail !== '') {
                    $candidates[$tail] = true;
                }
            }
        }

        if (is_string($property) && $property !== '') {
            $writeMap = $this->resolveWriteMap($mapper, $statement);
            if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
                foreach (WriteMapPropertyMatcher::columnsForProperty($this->writeMapColumnMap($mapper, $writeMap), $property) as $candidate) {
                    if ($candidate !== '') {
                        $candidates[$candidate] = true;
                    }
                }
            }
        }

        return array_keys($candidates);
    }

    private function isCurrentPropertyWhereToken(string $token, string $property): bool
    {
        if ($token === $property) {
            return true;
        }

        $root = $this->context->rootParamName($token);
        if ($root === $token) {
            return false;
        }

        return substr($token, strlen($root) + 1) === $property;
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderOwnerCollectionCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        return $this->renderGuardedCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderOwnerCollectionSnapshotMissFallbackAction(
        ?string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === null) {
            $this->failCollectionCacheMutation(
                $this->relationIdFromLiteral($relationIdLiteral),
                'write-graph owner snapshot miss fallback'
            );
        }

        return $this->renderOwnerCollectionCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderTargetCollectionCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        return $this->renderGuardedCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderTargetCollectionSnapshotMissFallbackAction(
        ?string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === null) {
            $this->failCollectionCacheMutation(
                $this->relationIdFromLiteral($relationIdLiteral),
                'write-graph target snapshot miss fallback'
            );
        }

        return $this->renderTargetCollectionCurrentKeyAction(
            $stableExpr,
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $indent
        );
    }

    private function relationIdFromLiteral(string $relationIdLiteral): string
    {
        return stripslashes(trim($relationIdLiteral, "'"));
    }

    /**
     * @return string[]
     */
    private function renderDynamicFieldsMutationGuardSetup(
        ?string $stableExpr,
        string $relationIdLiteral,
        ?string $snapshotVar = null
    ): array {
        if ($stableExpr === null || $stableExpr === 'true') {
            return [];
        }

        $relationId = $this->relationIdFromLiteral($relationIdLiteral);
        $message = var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        );

        if ($snapshotVar !== null) {
            return [
                "if (!is_array({$snapshotVar}) && !({$stableExpr})) {",
                "    throw new \\RuntimeException({$message});",
                '}',
            ];
        }

        return [
            "if (!({$stableExpr})) {",
            "    throw new \\RuntimeException({$message});",
            '}',
        ];
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string> $argVars
     * @return string[]
     */
    private function renderGuardedCurrentKeyAction(
        string $stableExpr,
        string $relationIdLiteral,
        array $paramOrder,
        array $argVars,
        int $counter,
        int $indent = 0
    ): array {
        if ($stableExpr === 'true') {
            return $this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
                $relationIdLiteral,
                $paramOrder,
                $argVars,
                $counter,
                $indent
            );
        }

        $lines = [];
        $pad = str_repeat(' ', $indent);
        $runtimeIndent = $indent + 4;
        $runtimePad = str_repeat(' ', $runtimeIndent);
        $relationId = $this->relationIdFromLiteral($relationIdLiteral);

        $lines[] = "{$pad}if ({$stableExpr}) {";
        foreach ($this->l2CacheSyncRenderer->renderCollectionCacheKeyEvictAction(
            $relationIdLiteral,
            $paramOrder,
            $argVars,
            $counter,
            $runtimeIndent
        ) as $line) {
            $lines[] = $line;
        }
        $lines[] = "{$pad}} else {";
        $lines[] = "{$runtimePad}throw new \\RuntimeException(" . var_export(
            "Cached collection relation '{$relationId}' requires deterministic old-key source when dynamic fields mutate collection key.",
            true
        ) . ');';
        $lines[] = "{$pad}}";

        return $lines;
    }

    private function failCollectionCacheMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }

    /**
     * @return array{statement:StatementIr, args:string[]}|null
     */
    private function resolveEntityCacheRefreshPlan(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $entityVar
    ): ?array {
        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        foreach ($mapper->getStatements() as $statement) {
            if (!$this->statementSupportsEntityCacheRefresh($statement, $resultMap)) {
                continue;
            }
            $paramToProperty = $this->matchEntityCacheRefreshParams($statement, $idColumns, $idProperties);
            if ($paramToProperty === null) {
                continue;
            }

            $args = [];
            foreach ($this->context->orderedParams($statement) as $paramName) {
                $property = $paramToProperty[$paramName] ?? null;
                if ($property === null) {
                    $args = [];
                    break;
                }
                $args[] = $this->renderReadExpr($mapper, $resultMap, $entityVar, $property);
            }
            if ($args === [] && $this->context->orderedParams($statement) !== []) {
                continue;
            }

            return [
                'statement' => $statement,
                'args' => $args,
            ];
        }

        return null;
    }

    private function statementSupportsEntityCacheRefresh(StatementIr $statement, ResultMapIr $resultMap): bool
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            return false;
        }
        if ($statement->getResultMapId() !== $resultMap->getId()) {
            return false;
        }
        if ($statement->isStream()) {
            return false;
        }
        if ($statement->isDynamic()) {
            return false;
        }
        if (
            $statement->getCriteriaId() !== null
            || $statement->getProjectionId() !== null
            || $statement->getPaginationId() !== null
        ) {
            return false;
        }
        if ($statement->getLockMode() !== null || $statement->getLockWait() !== null) {
            return false;
        }
        if ($statement->getPolicyScopeParam() !== null) {
            return false;
        }
        if ($statement->getSoftDeleteColumn() !== null || $statement->getWithDeletedParam() !== null) {
            return false;
        }
        if ($statement->getTenantColumn() !== null || $statement->getTenantParam() !== null) {
            return false;
        }
        if ($statement->getGlobalFilters() !== [] || $statement->getGlobalFilterParams() !== []) {
            return false;
        }
        if ($statement->getTextParams() !== [] || $statement->getTextSubstitution() !== null) {
            return false;
        }
        return true;
    }

    /**
     * @param string[] $idColumns
     * @param string[] $idProperties
     * @return array<string, string>|null
     */
    private function matchEntityCacheRefreshParams(
        StatementIr $statement,
        array $idColumns,
        array $idProperties
    ): ?array {
        $paramNames = $this->context->orderedParams($statement);
        if (count($paramNames) !== count($idColumns)) {
            return null;
        }

        $available = array_fill_keys($paramNames, true);
        $used = [];
        $mappedParams = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if ($property === null || $property === '') {
                return null;
            }
            $candidates = array_values(array_unique([$property, $column]));
            $match = null;
            foreach ($candidates as $candidate) {
                if (isset($available[$candidate]) && !isset($used[$candidate])) {
                    $match = $candidate;
                    break;
                }
            }
            if ($match === null) {
                return null;
            }
            $used[$match] = true;
            $mappedParams[$idx] = $match;
        }
        if (count($used) !== count($available)) {
            return null;
        }

        $sql = $statement->getSql();
        $paramToProperty = [];
        foreach ($idColumns as $idx => $column) {
            $paramName = $mappedParams[$idx] ?? null;
            $property = $idProperties[$idx] ?? null;
            if ($paramName === null || $property === null || $property === '') {
                return null;
            }
            $columnPattern = preg_quote($column, '/');
            $paramPattern = preg_quote($paramName, '/');
            $pattern = '/\b' . $columnPattern . '\b\s*=\s*(?:#\{' . $paramPattern . '\}|:' . $paramPattern . '\b)/i';
            if (preg_match($pattern, $sql) !== 1) {
                return null;
            }
            $paramToProperty[$paramName] = $property;
        }

        return $paramToProperty;
    }

    /**
     * @param StatementIr[] $statements
     */
    private function resolveWriteClient(array $statements): ?string
    {
        if ($statements === []) {
            return null;
        }

        $client = null;
        foreach ($statements as $statement) {
            $next = $statement->getClient();
            if ($client === null) {
                $client = $next;
                continue;
            }
            if ($client !== $next) {
                return null;
            }
        }

        return $client;
    }

    private function needsInsertResult(ResultMapIr $resultMap, StatementIr $statement): bool
    {
        if ($resultMap->getIdStrategy() !== ResultMapIr::ID_STRATEGY_GENERATED) {
            return false;
        }
        $type = $statement->getReturnType();
        return in_array($type, ['int', 'float', 'string'], true);
    }

    private function resultMapIdProperty(ResultMapIr $resultMap): ?string
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getKind() === FieldMapIr::KIND_ID) {
                return $field->getProperty();
            }
        }
        return null;
    }

    /**
     * @return array<string, bool>
     */
    private function resultMapFieldProperties(ResultMapIr $resultMap): array
    {
        $props = [];
        foreach ($resultMap->getFields() as $field) {
            $props[$field->getProperty()] = true;
        }
        return $props;
    }

    private function usesOwnerCollectionCache(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        $ownerRelations = $this->collectionCachePlanner->buildOwnerRelationIdsByType($mapper);
        return ($ownerRelations[ltrim($resultMap->getType(), '\\')] ?? []) !== [];
    }

    private function usesTargetCollectionCache(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        $targetRelations = $this->collectionCachePlanner->buildTargetRelationIdsByType($mapper);
        return ($targetRelations[ltrim($resultMap->getType(), '\\')] ?? []) !== [];
    }

    /**
     * @return array<string, string>
     */
    private function writeMapColumnMap(MapperIr $mapper, ?WriteMapIr $writeMap): array
    {
        if ($writeMap === null) {
            return [];
        }
        $map = [];
        foreach ($writeMap->getFields() as $field) {
            $map[$field->getColumn()] = $field->getProperty();
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $column = $prefix . $field->getColumn();
                $map[$column] = $embeddable->getProperty() . '.' . $field->getProperty();
            }
        }
        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function writeMapColumnsForResultMap(MapperIr $mapper, StatementIr $statement, ResultMapIr $resultMap): array
    {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap === null || $this->normalizeClassName($writeMap->getType()) !== ltrim($resultMap->getType(), '\\')) {
            return [];
        }

        return $this->writeMapColumnMap($mapper, $writeMap);
    }

    /**
     * @return array<string, mixed>
     */
    private function writeGraphWriteMapColumnsForResultMap(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $columns = [];
        foreach (array_merge($resultMap->getUpdateIds(), $resultMap->getDeleteIds()) as $statementId) {
            $statement = $mapper->getStatement($statementId);
            if (!$statement instanceof StatementIr) {
                continue;
            }
            foreach ($this->writeMapColumnsForResultMap($mapper, $statement, $resultMap) as $column => $property) {
                $columns[$column] = $property;
            }
        }

        return $columns;
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }
        return $mapper->getWriteMap($writeMapId);
    }

    private function resolveRelationTargetMap(MapperIr $mapper, RelationMapIr $relation): ?ResultMapIr
    {
        $id = $relation->getResultMapId();
        if ($id !== null) {
            return $mapper->getResultMap($id);
        }
        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            return null;
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return null;
        }
        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return null;
        }
        return $mapper->getResultMap($resultMapId);
    }

    private function requireStatement(MapperIr $mapper, string $id, string $kind): StatementIr
    {
        $statement = $mapper->getStatement($id);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$id}'");
        }
        if ($statement->getKind() !== $kind) {
            throw new \RuntimeException("Statement '{$id}' must be <{$kind}>");
        }
        return $statement;
    }

    private function requireDetachStatement(MapperIr $mapper, string $id): StatementIr
    {
        $statement = $mapper->getStatement($id);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$id}'");
        }
        $kind = $statement->getKind();
        if (!in_array($kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
            throw new \RuntimeException("Detach statement '{$id}' must be <update> or <delete>");
        }
        return $statement;
    }

    private function findField(ResultMapIr $resultMap, string $property): ?FieldMapIr
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }
        return null;
    }

    private function findEmbeddableField(EmbeddableMapIr $map, string $property): ?FieldMapIr
    {
        foreach ($map->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return $field;
            }
        }
        return null;
    }

    private function normalizeClassName(string $name): string
    {
        return ltrim($name, '\\');
    }

    private function renderInterfaceInsertGraph(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getInsertIds() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->insertGraphMethodName($resultMap);
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for insertGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function insertGraph(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateGraph(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'if ($fields !== null) {';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            if ($this->hasOwnedUpdates($mapper, $resultMap)) {
                $method = $this->context->updateGraphFieldsMethodName($resultMap);
            } else {
                $method = $this->context->updateFieldsMethodName($resultMap);
            }
            $lines[] = "    if (\$entity instanceof {$entityType}) {";
            $lines[] = "        \$this->{$method}(\$entity, \$fields);";
            $lines[] = "        return;";
            $lines[] = "    }";
        }
        $lines[] = '}';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $hasUpdate = $resultMap->getUpdateIds() !== [];
            $hasOwnedUpdates = $this->hasOwnedUpdates($mapper, $resultMap);
            if (!$hasUpdate && !$hasOwnedUpdates) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            if ($hasUpdate && $hasOwnedUpdates) {
                $method = $this->context->updateGraphMethodName($resultMap);
            } elseif ($hasUpdate) {
                $method = $this->context->updateSelfMethodName($resultMap);
            } else {
                $method = $this->context->updateGraphMethodName($resultMap);
            }
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for updateGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function updateGraph(object \$entity, ?array \$fields = null): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceDeleteGraph(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($resultMap->getDeleteIds() === []) {
                continue;
            }
            $entityType = '\\' . ltrim($resultMap->getType(), '\\');
            $method = $this->context->deleteGraphMethodName($resultMap);
            $lines[] = "if (\$entity instanceof {$entityType}) {";
            $lines[] = "    \$this->{$method}(\$entity);";
            $lines[] = "    return;";
            $lines[] = "}";
        }
        $lines[] = "throw new \\RuntimeException('Unsupported entity for deleteGraph: ' . \$entity::class);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function deleteGraph(object \$entity): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceRemoveOrphans(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval()) {
                    continue;
                }
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $target = $this->resolveRelationTargetMap($mapper, $relation);
                if ($target === null || $target->getDeleteIds() === []) {
                    continue;
                }
                $property = $relation->getProperty();
                $method = $this->context->orphanRemovalMethodName($resultMap, $property);
                $propExpr = var_export($property, true);
                $lines[] = "if (\$relation === {$propExpr}) {";
                $lines[] = "    \$this->{$method}(\$items);";
                $lines[] = "    return;";
                $lines[] = "}";
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$relation);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function removeOrphans(string \$relation, iterable \$items): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceRemoveOrphansByOwner(MapperIr $mapper): string
    {
        $lines = [];
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval()) {
                    continue;
                }
                if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                if ($relation->getOrphanRemovalByOwnerId() === null) {
                    continue;
                }
                $property = $relation->getProperty();
                $method = $this->context->orphanRemovalByOwnerMethodName($resultMap, $property);
                $propExpr = var_export($property, true);
                $lines[] = "if (\$relation === {$propExpr}) {";
                $lines[] = "    \$this->{$method}(\$owner);";
                $lines[] = "    return;";
                $lines[] = "}";
            }
        }
        $lines[] = "throw new \\RuntimeException('Unsupported orphan relation: ' . \$relation);";

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function removeOrphansByOwner(string \$relation, object \$owner): void
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceExtractId(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $idProperties = $this->context->resultMapIdProperties($resultMap);
            if ($idProperties === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $lines[] = '    ' . var_export($entityClass, true) . ' => static function(object $entity): mixed {';
            if (count($idProperties) === 1) {
                $idProperty = $idProperties[0];
                $readExpr = $this->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
                $lines[] = "        return {$readExpr};";
            } else {
                $parts = [];
                foreach ($idProperties as $index => $idProperty) {
                    $var = '$id' . $index;
                    $readExpr = $this->renderReadExpr($mapper, $resultMap, '$entity', $idProperty);
                    $lines[] = "        {$var} = {$readExpr};";
                    $lines[] = "        if ({$var} === null || {$var} === '' || {$var} === 0) {";
                        $lines[] = "            return null;";
                    $lines[] = "        }";
                    $parts[] = $var;
                }
                $joined = implode(', ', $parts);
                $lines[] = "        return [{$joined}];";
            }
            $lines[] = '    },';
        }
        $lines[] = '];';
        $lines[] = '$__fn = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__fn === null) {';
        $lines[] = '    return null;';
        $lines[] = '}';
        $lines[] = 'return $__fn($entity);';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function extractId(object \$entity): mixed
    {
{$body}
    }
PHP;
    }

    private function renderInterfacePersistMissingIdPolicy(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $method = $this->context->persistMissingIdMethodName($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    return 'error';";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}();';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function persistMissingIdPolicy(object \$entity): string
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceIdentityType(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $identityType = $this->context->identityTypeLiteral($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $identityType . ',';
        }
        $lines[] = '];';
        $lines[] = '$__type = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__type === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for identityType: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $__type;';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function identityType(object \$entity): string
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceSnapshotEntity(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $entityClass = ltrim($resultMap->getType(), '\\');
            $method = $this->context->snapshotMethodName($resultMap);
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . var_export($method, true) . ',';
        }
        $lines[] = '];';
        $lines[] = '$__method = $__map[$entity::class] ?? null;';
        $lines[] = 'if ($__method === null) {';
        $lines[] = "    throw new \\RuntimeException('Unsupported entity for snapshot: ' . \$entity::class);";
        $lines[] = '}';
        $lines[] = 'return $this->{$__method}($entity);';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function snapshotEntity(object \$entity): array
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceSupportsFieldUpdate(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $supported = 'true';
            foreach ($updateIds as $updateId) {
                $statement = $this->requireStatement($mapper, $updateId, StatementIr::KIND_UPDATE);
                if (!$this->statementHasParam($statement, 'fields')) {
                    $supported = 'false';
                    break;
                }
            }
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $supported . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? false;';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function supportsFieldUpdate(object \$entity): bool
    {
{$body}
    }
PHP;
    }

    private function renderInterfaceUpdateFieldsAllowlistUnified(MapperIr $mapper): string
    {
        $lines = [];
        $lines[] = 'static $__map = [';
        foreach ($mapper->getResultMaps() as $resultMap) {
            $updateIds = $resultMap->getUpdateIds();
            if ($updateIds === []) {
                continue;
            }
            $entityClass = ltrim($resultMap->getType(), '\\');
            $items = $this->buildUpdateAllowlistItems($mapper, $resultMap, $updateIds);
            $literal = $items === [] ? '[]' : '[' . implode(', ', $items) . ']';
            $lines[] = '    ' . var_export($entityClass, true) . ' => ' . $literal . ',';
        }
        $lines[] = '];';
        $lines[] = 'return $__map[$entity::class] ?? null;';

        $body = CodeWriter::fromLines($lines);
        return <<<PHP
    public function updateFieldsAllowlist(object \$entity): ?array
    {
{$body}
    }
PHP;
    }
}
