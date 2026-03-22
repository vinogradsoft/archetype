<?php
declare(strict_types=1);

namespace Archetype\Codegen\Parser;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\PaginationIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

final class NameCollisionValidator
{
    use MapperParserHelpers;

    public function validate(MapperIr $mapper): void
    {
        $this->validateGeneratedDataAccessMethodNames($mapper);
        $this->validateGeneratedMapperMethodNames($mapper);
        $this->validateGeneratedObjectConstructorMethodNames($mapper);
        $this->validateGeneratedOverlayMethodNames($mapper);
    }


    private function validateGeneratedDataAccessMethodNames(MapperIr $mapper): void
    {
        $seen = [];

        $this->registerGeneratedDataAccessMethodName(
            $seen,
            '__construct',
            "data-access infrastructure method '__construct'"
        );
        if ($this->mapperUsesResultCache($mapper)) {
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheKey',
                "data-access infrastructure method 'resultCacheKey'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheGet',
                "data-access infrastructure method 'resultCacheGet'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCachePut',
                "data-access infrastructure method 'resultCachePut'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheClear',
                "data-access infrastructure method 'resultCacheClear'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheModeReadAllowed',
                "data-access infrastructure method 'resultCacheModeReadAllowed'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheModeWriteAllowed',
                "data-access infrastructure method 'resultCacheModeWriteAllowed'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheResolveTtl',
                "data-access infrastructure method 'resultCacheResolveTtl'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheRegionTimestamp',
                "data-access infrastructure method 'resultCacheRegionTimestamp'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheTouchRegion',
                "data-access infrastructure method 'resultCacheTouchRegion'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheInvalidateQueryRegions',
                "data-access infrastructure method 'resultCacheInvalidateQueryRegions'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheInvalidateNow',
                "data-access infrastructure method 'resultCacheInvalidateNow'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'resultCacheNormalizeRegions',
                "data-access infrastructure method 'resultCacheNormalizeRegions'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'l2QueryCacheRegions',
                "data-access infrastructure method 'l2QueryCacheRegions'"
            );
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'l2EvictQueryRegions',
                "data-access infrastructure method 'l2EvictQueryRegions'"
            );
        }
        if ($this->mapperUsesEntityCache($mapper) || $this->mapperUsesCollectionCache($mapper)) {
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                'l2CacheTransactionExecutor',
                "data-access infrastructure method 'l2CacheTransactionExecutor'"
            );
        }

        foreach ($mapper->getStatements() as $statement) {
            $statementId = $statement->getId();
            $this->registerGeneratedDataAccessMethodName(
                $seen,
                $statementId,
                "statement '{$statementId}'"
            );

            $selectKey = $statement->getSelectKey();
            if ($selectKey !== null && $selectKey->getKeyFromParam() === null && $selectKey->getSql() !== '') {
                $selectKeyMethod = '__selectKeyFor' . ucfirst($statementId);
                $this->registerGeneratedDataAccessMethodName(
                    $seen,
                    $selectKeyMethod,
                    "selectKey helper for statement '{$statementId}'"
                );
            }
        }
    }


    private function validateGeneratedMapperMethodNames(MapperIr $mapper): void
    {
        $seen = [];

        $this->registerGeneratedMapperMethodName(
            $seen,
            '__construct',
            "mapper infrastructure method '__construct'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'setIdentityMap',
            "mapper infrastructure method 'setIdentityMap'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'setSnapshotMap',
            "mapper infrastructure method 'setSnapshotMap'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'identityGet',
            "mapper infrastructure method 'identityGet'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'identityPut',
            "mapper infrastructure method 'identityPut'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'identityRemove',
            "mapper infrastructure method 'identityRemove'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'snapshotPut',
            "mapper infrastructure method 'snapshotPut'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'snapshotGet',
            "mapper infrastructure method 'snapshotGet'"
        );
        $this->registerGeneratedMapperMethodName(
            $seen,
            'snapshotRemove',
            "mapper infrastructure method 'snapshotRemove'"
        );
        if ($this->mapperUsesL2CacheApi($mapper)) {
            $this->registerGeneratedMapperMethodName(
                $seen,
                'containsEntity',
                "mapper infrastructure method 'containsEntity'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictEntity',
                "mapper infrastructure method 'evictEntity'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictEntityRegion',
                "mapper infrastructure method 'evictEntityRegion'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'entityCacheRegions',
                "mapper infrastructure method 'entityCacheRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'containsCollection',
                "mapper infrastructure method 'containsCollection'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictCollection',
                "mapper infrastructure method 'evictCollection'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictCollectionRegion',
                "mapper infrastructure method 'evictCollectionRegion'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'collectionCacheRegions',
                "mapper infrastructure method 'collectionCacheRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'queryCacheRegions',
                "mapper infrastructure method 'queryCacheRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictQueryRegions',
                "mapper infrastructure method 'evictQueryRegions'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'evictAllRegions',
                "mapper infrastructure method 'evictAllRegions'"
            );
        }

        foreach ($mapper->getStatements() as $statement) {
            $statementId = $statement->getId();
            $this->registerGeneratedMapperMethodName(
                $seen,
                $statementId,
                "statement '{$statementId}'"
            );
            if ($statement->getKind() !== StatementIr::KIND_SELECT) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'execute' . ucfirst($statementId) . 'Dml',
                    "statement execution helper for statement '{$statementId}'"
                );
            }
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
                if (!$relation->isLazy()) {
                    continue;
                }
                $loaderMethod = 'load' . $this->studlyIdentifier($relation->getProperty());
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    $loaderMethod,
                    "lazy loader for relation '{$resultMap->getId()}.{$relation->getProperty()}'"
                );
            }
        }

        $hasIdentityMethods = false;
        foreach ($mapper->getResultMaps() as $resultMap) {
            if ($this->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            $hasIdentityMethods = true;
            $short = $this->shortClassName($resultMap->getType());
            $this->registerGeneratedMapperMethodName(
                $seen,
                'attach' . $short,
                "identity-map method for resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'merge' . $short,
                "identity-map method for resultMap '{$resultMap->getId()}'"
            );
        }
        if ($hasIdentityMethods
            && !$this->hasStatementIdExact($mapper, 'attach')
            && !$this->hasStatementIdExact($mapper, 'merge')
        ) {
            $this->registerGeneratedMapperMethodName(
                $seen,
                'attach',
                "identity-map interface method 'attach'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'merge',
                "identity-map interface method 'merge'"
            );
        }

        $hasWriteGraphInterfaceMethods = false;
        foreach ($mapper->getResultMaps() as $resultMap) {
            $short = $this->shortClassName($resultMap->getType());
            $insertIds = $resultMap->getInsertIds();
            $updateIds = $resultMap->getUpdateIds();
            $deleteIds = $resultMap->getDeleteIds();
            $hasOwnedUpdates = $this->mapperHasOwnedUpdates($mapper, $resultMap);

            if ($insertIds !== [] || $updateIds !== [] || $deleteIds !== []) {
                $hasWriteGraphInterfaceMethods = true;
            }
            if ($insertIds !== []) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'insert' . $short . 'Graph',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            if ($updateIds !== [] || $hasOwnedUpdates) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'Graph',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            if ($updateIds !== [] && $hasOwnedUpdates) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'GraphFields',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            if ($updateIds !== []) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'Self',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'Fields',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'supportsUpdate' . $short . 'Fields',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'update' . $short . 'FieldsAllowlist',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            $this->registerGeneratedMapperMethodName(
                $seen,
                'persist' . $short . 'MissingId',
                "write-graph method for resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'snapshot' . $short,
                "write-graph/identity method for resultMap '{$resultMap->getId()}'"
            );
            if ($deleteIds !== []) {
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'delete' . $short . 'Graph',
                    "write-graph method for resultMap '{$resultMap->getId()}'"
                );
            }
            foreach ($resultMap->getCollections() as $relation) {
                if (!$relation->isOrphanRemoval() || $relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                    continue;
                }
                $relationStudly = $this->studlyIdentifier($relation->getProperty());
                if ($relation->getOrphanRemovalByOwnerId() !== null) {
                    $this->registerGeneratedMapperMethodName(
                        $seen,
                        'delete' . $short . $relationStudly . 'OrphansByOwner',
                        "write-graph orphanRemovalByOwner method for relation '{$resultMap->getId()}.{$relation->getProperty()}'"
                    );
                }
                $target = $this->resolveRelationTargetResultMap($mapper, $relation);
                if ($relation->getDeleteBatchId() === null && ($target === null || $target->getDeleteIds() === [])) {
                    continue;
                }
                $this->registerGeneratedMapperMethodName(
                    $seen,
                    'delete' . $short . $relationStudly . 'Orphans',
                    "write-graph orphanRemoval method for relation '{$resultMap->getId()}.{$relation->getProperty()}'"
                );
            }
        }
        if ($hasWriteGraphInterfaceMethods) {
            $this->registerGeneratedMapperMethodName(
                $seen,
                'insertGraph',
                "write-graph interface method 'insertGraph'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'updateGraph',
                "write-graph interface method 'updateGraph'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'deleteGraph',
                "write-graph interface method 'deleteGraph'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'removeOrphans',
                "write-graph interface method 'removeOrphans'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'removeOrphansByOwner',
                "write-graph interface method 'removeOrphansByOwner'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'extractId',
                "write-graph interface method 'extractId'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'identityType',
                "write-graph interface method 'identityType'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'persistMissingIdPolicy',
                "write-graph interface method 'persistMissingIdPolicy'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'snapshotEntity',
                "write-graph interface method 'snapshotEntity'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'supportsFieldUpdate',
                "write-graph interface method 'supportsFieldUpdate'"
            );
            $this->registerGeneratedMapperMethodName(
                $seen,
                'updateFieldsAllowlist',
                "write-graph interface method 'updateFieldsAllowlist'"
            );
        }
    }


    private function validateGeneratedObjectConstructorMethodNames(MapperIr $mapper): void
    {
        $seen = [];

        foreach ($mapper->getEmbeddableMaps() as $embeddableMap) {
            $short = $this->shortClassName($embeddableMap->getType());
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'buildEmbeddableFor' . $short,
                "embeddableMap '{$embeddableMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'refEmbeddable' . $short,
                "embeddableMap '{$embeddableMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'builderEmbeddable' . $short,
                "embeddableMap '{$embeddableMap->getId()}'"
            );
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            $short = $this->shortClassName($resultMap->getType());
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'buildFor' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'hydrateFor' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'ref' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'builder' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
            $this->registerGeneratedObjectConstructorMethodName(
                $seen,
                'hydrator' . $short,
                "resultMap '{$resultMap->getId()}'"
            );
        }
    }


    private function validateGeneratedOverlayMethodNames(MapperIr $mapper): void
    {
        $this->validateGeneratedCriteriaMethodNames($mapper);
        $this->validateGeneratedProjectionMethodNames($mapper);
        $this->validateGeneratedPaginationMethodNames($mapper);
    }


    private function validateGeneratedCriteriaMethodNames(MapperIr $mapper): void
    {
        foreach ($mapper->getCriteriaList() as $criteria) {
            $criteriaId = $criteria->getId();
            $seen = [];

            $this->registerGeneratedMethodName(
                $seen,
                'limit',
                "criteria '{$criteriaId}' infrastructure method 'limit'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'offset',
                "criteria '{$criteriaId}' infrastructure method 'offset'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'apply',
                "criteria '{$criteriaId}' infrastructure method 'apply'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendWhere',
                "criteria '{$criteriaId}' infrastructure method 'appendWhere'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOrder',
                "criteria '{$criteriaId}' infrastructure method 'appendOrder'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendLimit',
                "criteria '{$criteriaId}' infrastructure method 'appendLimit'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOffset',
                "criteria '{$criteriaId}' infrastructure method 'appendOffset'",
                'criteria'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'nextParamName',
                "criteria '{$criteriaId}' infrastructure method 'nextParamName'",
                'criteria'
            );

            foreach ($criteria->getFields() as $field) {
                $fieldName = $field->getName();
                $fieldStudly = $this->studlyIdentifier($fieldName);
                foreach ($field->getOps() as $op) {
                    $opStudly = $this->studlyIdentifier($op);
                    $method = 'where' . $fieldStudly . $opStudly;
                    $this->registerGeneratedMethodName(
                        $seen,
                        $method,
                        "criteria '{$criteriaId}' field '{$fieldName}' op '{$op}'",
                        'criteria'
                    );
                }
            }

            foreach ($criteria->getSorts() as $sort) {
                $sortName = $sort->getName();
                $sortStudly = $this->studlyIdentifier($sortName);
                $this->registerGeneratedMethodName(
                    $seen,
                    'orderBy' . $sortStudly . 'Asc',
                    "criteria '{$criteriaId}' sort '{$sortName}' (ASC)",
                    'criteria'
                );
                $this->registerGeneratedMethodName(
                    $seen,
                    'orderBy' . $sortStudly . 'Desc',
                    "criteria '{$criteriaId}' sort '{$sortName}' (DESC)",
                    'criteria'
                );
            }
        }
    }


    private function validateGeneratedProjectionMethodNames(MapperIr $mapper): void
    {
        foreach ($mapper->getProjectionList() as $projection) {
            $projectionId = $projection->getId();
            $seen = [];

            $this->registerGeneratedMethodName(
                $seen,
                'apply',
                "projection '{$projectionId}' infrastructure method 'apply'",
                'projection'
            );

            foreach ($projection->getFields() as $field) {
                $fieldName = $field->getName();
                $fieldStudly = $this->studlyIdentifier($fieldName);
                $this->registerGeneratedMethodName(
                    $seen,
                    'select' . $fieldStudly,
                    "projection '{$projectionId}' field '{$fieldName}' select method",
                    'projection'
                );
                $this->registerGeneratedMethodName(
                    $seen,
                    'groupBy' . $fieldStudly,
                    "projection '{$projectionId}' field '{$fieldName}' group method",
                    'projection'
                );
            }

            foreach ($projection->getAggregates() as $aggregate) {
                $aggregateName = $aggregate->getName();
                $aggregateStudly = $this->studlyIdentifier($aggregateName);
                $this->registerGeneratedMethodName(
                    $seen,
                    'select' . $aggregateStudly,
                    "projection '{$projectionId}' aggregate '{$aggregateName}' select method",
                    'projection'
                );
            }
        }
    }


    private function validateGeneratedPaginationMethodNames(MapperIr $mapper): void
    {
        foreach ($mapper->getPaginationList() as $pagination) {
            $paginationId = $pagination->getId();
            $seen = [];

            $this->registerGeneratedMethodName(
                $seen,
                'page',
                "pagination '{$paginationId}' infrastructure method 'page'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'limit',
                "pagination '{$paginationId}' infrastructure method 'limit'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'offset',
                "pagination '{$paginationId}' infrastructure method 'offset'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'apply',
                "pagination '{$paginationId}' infrastructure method 'apply'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendWhere',
                "pagination '{$paginationId}' infrastructure method 'appendWhere'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOrder',
                "pagination '{$paginationId}' infrastructure method 'appendOrder'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendLimit',
                "pagination '{$paginationId}' infrastructure method 'appendLimit'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'appendOffset',
                "pagination '{$paginationId}' infrastructure method 'appendOffset'",
                'pagination'
            );
            $this->registerGeneratedMethodName(
                $seen,
                'nextParamName',
                "pagination '{$paginationId}' infrastructure method 'nextParamName'",
                'pagination'
            );

            if ($pagination->getMode() === PaginationIr::MODE_KEYSET) {
                $this->registerGeneratedMethodName(
                    $seen,
                    'after',
                    "pagination '{$paginationId}' infrastructure method 'after'",
                    'pagination'
                );
                foreach ($pagination->getFields() as $field) {
                    $fieldName = $field->getName();
                    $fieldStudly = $this->studlyIdentifier($fieldName);
                    $this->registerGeneratedMethodName(
                        $seen,
                        'after' . $fieldStudly,
                        "pagination '{$paginationId}' field '{$fieldName}' cursor method",
                        'pagination'
                    );
                }
            }
        }
    }


    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedDataAccessMethodName(array &$seen, string $name, string $origin): void
    {
        $this->registerGeneratedMethodName($seen, $name, $origin, 'data-access');
    }


    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedMapperMethodName(array &$seen, string $name, string $origin): void
    {
        $this->registerGeneratedMethodName($seen, $name, $origin, 'mapper');
    }


    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedObjectConstructorMethodName(array &$seen, string $name, string $origin): void
    {
        $this->registerGeneratedMethodName($seen, $name, $origin, 'object-constructor');
    }


    /**
     * @param array<string, array{name:string, origin:string}> $seen
     */
    private function registerGeneratedMethodName(
        array &$seen,
        string $name,
        string $origin,
        string $surface
    ): void {
        $normalized = strtolower($name);
        $prev = $seen[$normalized] ?? null;
        if ($prev !== null) {
            throw new MapperParseException(
                "Generated {$surface} method name collision (case-insensitive): "
                . "'{$prev['name']}' ({$prev['origin']}) and '{$name}' ({$origin})"
            );
        }

        $seen[$normalized] = ['name' => $name, 'origin' => $origin];
    }


    private function studlyIdentifier(string $value): string
    {
        $value = str_replace(['-', '_'], ' ', $value);
        $value = ucwords($value);
        return str_replace(' ', '', $value);
    }


    private function shortClassName(string $fqcn): string
    {
        $fqcn = trim($fqcn, '\\');
        $parts = explode('\\', $fqcn);
        return end($parts) ?: '';
    }


    private function mapperUsesResultCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getKind() === StatementIr::KIND_SELECT && $statement->getResultCacheTtl() !== null) {
                return true;
            }
        }

        return false;
    }


    private function mapperUsesEntityCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            if (!$resultMap->hasCache()) {
                continue;
            }
            if ($this->resultMapIdColumns($resultMap) === []) {
                continue;
            }
            return true;
        }

        return false;
    }


    private function mapperUsesCollectionCache(MapperIr $mapper): bool
    {
        foreach ($mapper->getResultMaps() as $resultMap) {
            foreach ($resultMap->getCollections() as $relation) {
                if ($relation->hasCache()) {
                    return true;
                }
            }
        }
        return false;
    }


    private function mapperUsesL2CacheApi(MapperIr $mapper): bool
    {
        return $this->mapperUsesResultCache($mapper)
            || $this->mapperUsesEntityCache($mapper)
            || $this->mapperUsesCollectionCache($mapper);
    }


    private function hasStatementIdExact(MapperIr $mapper, string $statementId): bool
    {
        foreach ($mapper->getStatements() as $statement) {
            if ($statement->getId() === $statementId) {
                return true;
            }
        }

        return false;
    }


    private function mapperHasOwnedUpdates(MapperIr $mapper, ResultMapIr $resultMap): bool
    {
        foreach (array_merge($resultMap->getAssociations(), $resultMap->getCollections()) as $relation) {
            if ($relation->getOwnership() === RelationMapIr::OWNERSHIP_LINK) {
                return true;
            }
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_OWNED) {
                continue;
            }
            if ($relation->getKind() === RelationMapIr::KIND_COLLECTION && $relation->getUpdateBatchId() !== null) {
                return true;
            }
            $target = $this->resolveRelationTargetResultMap($mapper, $relation);
            if ($target !== null && $target->getUpdateIds() !== []) {
                return true;
            }
        }

        return false;
    }


    private function resolveRelationTargetResultMap(MapperIr $mapper, RelationMapIr $relation): ?ResultMapIr
    {
        $resultMapId = $relation->getResultMapId();
        if ($resultMapId !== null) {
            return $mapper->getResultMap($resultMapId);
        }

        $selectId = $relation->getSelectId();
        if ($selectId === null) {
            return null;
        }
        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            return null;
        }
        $selectResultMapId = $statement->getResultMapId();
        if ($selectResultMapId === null) {
            return null;
        }

        return $mapper->getResultMap($selectResultMapId);
    }
}
