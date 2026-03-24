<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\CollectionSelectCachePlan;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class L2CollectionCachePlanner
{
    public function __construct(
        private readonly GeneratorContext $context
    ) {}

    public function usesCollectionCache(MapperIr $mapper): bool
    {
        return $this->buildRelationConfigs($mapper) !== [];
    }

    /**
     * @return array{
     *   relationId:string,
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   ownerType:string,
     *   targetType:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   ownerLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   },
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }|null
     */
    public function supportedRelation(MapperIr $mapper, string $ownerType, string $property): ?array
    {
        $relationId = ltrim($ownerType, '\\') . '::' . $property;
        $config = $this->buildRelationConfigs($mapper)[$relationId] ?? null;
        if (!is_array($config)) {
            return null;
        }

        return ['relationId' => $relationId] + $config;
    }

    /**
     * Plan collection-select cache support for a relation.
     *
     * Decides: eligibility, statement selection, identity derivation, param order.
     * Renderer derives emission context (method names, relation tree) from resultMapId.
     */
    public function planCollectionSelectCacheSupport(
        MapperIr $mapper,
        string $ownerType,
        string $property,
        string $selectId,
        ?string $batchSelectId,
        bool $isBatch,
    ): ?CollectionSelectCachePlan {
        $support = $this->supportedRelation($mapper, $ownerType, $property);
        if ($support === null || $selectId === '') {
            return null;
        }

        $statementId = $isBatch ? ($batchSelectId ?? $selectId) : $selectId;
        $statement = $mapper->getStatement($statementId);
        if ($statement === null || $statement->getKind() !== StatementIr::KIND_SELECT || $statement->isStream()) {
            return null;
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null) {
            return null;
        }
        $resultMap = $mapper->getResultMap($resultMapId);
        if ($resultMap === null) {
            return null;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $identityEnabled = $idColumns !== [] && !$statement->isReadOnly() && !$statement->isNoIdentity();

        $paramOrder = is_array($support['paramOrder'] ?? null) ? $support['paramOrder'] : [];
        if ($paramOrder === []) {
            $paramOrder = $this->context->orderedParams($statement);
        }

        return new CollectionSelectCachePlan(
            $support['relationId'],
            $statementId,
            $resultMapId,
            $paramOrder,
            $idColumns,
            $identityEnabled,
        );
    }

    /**
     * @return array<string, array{
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   ownerType:string,
     *   targetType:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   ownerLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   },
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }>
     */
    public function buildRelationConfigs(MapperIr $mapper): array
    {
        $config = [];
        foreach ($mapper->getResultMaps() as $ownerMap) {
            foreach ($ownerMap->getCollections() as $relation) {
                $supported = $this->resolveSupportedRelation($mapper, $ownerMap, $relation);
                if ($supported === null) {
                    continue;
                }

                $relationId = $supported['relationId'];
                unset($supported['relationId']);

                $existing = $config[$relationId] ?? null;
                if ($existing !== null) {
                    if ($existing !== $supported) {
                        throw new \RuntimeException(
                            "Conflicting collection cache config for relation '{$relationId}'."
                        );
                    }
                    continue;
                }

                $config[$relationId] = $supported;
            }
        }

        ksort($config);

        return $config;
    }

    /**
     * @return array<string, string[]>
     */
    public function buildOwnerRelationIdsByType(MapperIr $mapper): array
    {
        $affected = [];
        foreach ($this->buildRelationConfigs($mapper) as $relationId => $config) {
            $type = $config['ownerType'];
            if (!isset($affected[$type])) {
                $affected[$type] = [];
            }
            if (!in_array($relationId, $affected[$type], true)) {
                $affected[$type][] = $relationId;
            }
        }

        ksort($affected);
        foreach ($affected as &$relationIds) {
            sort($relationIds);
        }
        unset($relationIds);

        return $affected;
    }

    /**
     * @return array<string, string[]>
     */
    public function buildTargetRelationIdsByType(MapperIr $mapper): array
    {
        $affected = [];
        foreach ($this->buildRelationConfigs($mapper) as $relationId => $config) {
            $type = $config['targetType'];
            if (!isset($affected[$type])) {
                $affected[$type] = [];
            }
            if (!in_array($relationId, $affected[$type], true)) {
                $affected[$type][] = $relationId;
            }
        }

        ksort($affected);
        foreach ($affected as &$relationIds) {
            sort($relationIds);
        }
        unset($relationIds);

        return $affected;
    }

    /**
     * @return array<string, list<array{
     *   relationId:string,
     *   ownerMapId:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   ownerLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }>>
     */
    public function buildOwnerCrudRelationConfigsByStatementId(MapperIr $mapper): array
    {
        $config = [];
        $relationConfigs = $this->buildRelationConfigs($mapper);

        foreach ($mapper->getResultMaps() as $ownerMap) {
            $normalizedType = ltrim($ownerMap->getType(), '\\');
            $entries = [];
            foreach ($relationConfigs as $relationId => $relationConfig) {
                if (($relationConfig['ownerType'] ?? null) !== $normalizedType) {
                    continue;
                }
                $entries[] = [
                    'relationId' => $relationId,
                    'ownerMapId' => $ownerMap->getId(),
                    'paramOrder' => $relationConfig['paramOrder'],
                    'paramColumns' => $relationConfig['paramColumns'],
                    'ownerProperties' => $relationConfig['ownerProperties'],
                    'ownerLookup' => $relationConfig['ownerLookup'],
                ];
            }
            if ($entries === []) {
                continue;
            }

            foreach ($this->resultMapCrudStatementIds($ownerMap) as $statementId) {
                if (!isset($config[$statementId])) {
                    $config[$statementId] = [];
                }
                foreach ($entries as $entry) {
                    if (!in_array($entry, $config[$statementId], true)) {
                        $config[$statementId][] = $entry;
                    }
                }
                usort(
                    $config[$statementId],
                    static fn(array $left, array $right): int => strcmp($left['relationId'], $right['relationId'])
                );
            }
        }

        ksort($config);

        return $config;
    }

    /**
     * @return array<string, list<array{
     *   relationId:string,
     *   ownerMapId:string,
     *   targetMapId:string,
     *   mutationType:string,
     *   batchParam:?string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   ownerLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   },
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }>>
     */
    public function buildMutationRelationConfigsByStatementId(MapperIr $mapper): array
    {
        $config = [];

        foreach ($mapper->getResultMaps() as $ownerMap) {
            foreach ($ownerMap->getCollections() as $relation) {
                $supported = $this->resolveSupportedRelation($mapper, $ownerMap, $relation);
                if ($supported === null) {
                    continue;
                }

                $entry = [
                    'relationId' => $supported['relationId'],
                    'ownerMapId' => $ownerMap->getId(),
                    'targetMapId' => $this->requireTargetMapId($mapper, $relation),
                    'mutationType' => '',
                    'batchParam' => null,
                    'paramOrder' => $supported['paramOrder'],
                    'paramColumns' => $supported['paramColumns'],
                    'ownerProperties' => $supported['ownerProperties'],
                    'targetProperties' => $supported['targetProperties'],
                    'targetLookup' => $supported['targetLookup'],
                ];

                foreach ($this->relationMutationStatements($mapper, $relation) as $mutation) {
                    $statementId = $mutation['statementId'];
                    $entry['mutationType'] = $mutation['mutationType'];
                    $entry['batchParam'] = $mutation['batchParam'];
                    if (!isset($config[$statementId])) {
                        $config[$statementId] = [];
                    }
                    if (!in_array($entry, $config[$statementId], true)) {
                        $config[$statementId][] = $entry;
                    }
                    usort(
                        $config[$statementId],
                        static fn(array $left, array $right): int => strcmp($left['relationId'], $right['relationId'])
                    );
                }
            }
        }

        ksort($config);

        return $config;
    }

    /**
     * @return array<string, list<array{
     *   relationId:string,
     *   targetMapId:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }>>
     */
    public function buildTargetCrudRelationConfigsByStatementId(MapperIr $mapper): array
    {
        $config = [];
        $relationConfigs = $this->buildRelationConfigs($mapper);

        foreach ($mapper->getResultMaps() as $targetMap) {
            $normalizedType = ltrim($targetMap->getType(), '\\');
            $entries = [];
            foreach ($relationConfigs as $relationId => $relationConfig) {
                if (($relationConfig['targetType'] ?? null) !== $normalizedType) {
                    continue;
                }
                $entries[] = [
                    'relationId' => $relationId,
                    'targetMapId' => $targetMap->getId(),
                    'paramOrder' => $relationConfig['paramOrder'],
                    'paramColumns' => $relationConfig['paramColumns'],
                    'targetProperties' => $relationConfig['targetProperties'],
                    'targetLookup' => $relationConfig['targetLookup'],
                ];
            }
            if ($entries === []) {
                continue;
            }

            foreach ($this->resultMapCrudStatementIds($targetMap) as $statementId) {
                if (!isset($config[$statementId])) {
                    $config[$statementId] = [];
                }
                foreach ($entries as $entry) {
                    if (!in_array($entry, $config[$statementId], true)) {
                        $config[$statementId][] = $entry;
                    }
                }
                usort(
                    $config[$statementId],
                    static fn(array $left, array $right): int => strcmp($left['relationId'], $right['relationId'])
                );
            }
        }

        ksort($config);

        return $config;
    }

    /**
     * @return array{
     *   relationId:string,
     *   usage:string,
     *   region:string,
     *   idColumns:string[],
     *   ownerType:string,
     *   targetType:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>,
     *   ownerProperties:?array<string, string>,
     *   ownerLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   },
     *   targetProperties:?array<string, string>,
     *   targetLookup:?array{
     *     statementId:string,
     *     paramOrder:string[],
     *     paramColumns:array<string, string>
     *   }
     * }|null
     */
    private function resolveSupportedRelation(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation
    ): ?array {
        if (!$relation->hasCache()) {
            return null;
        }
        if ($relation->getSelectId() === null) {
            return null;
        }

        $usage = $relation->getCacheUsage();
        $region = $relation->getCacheRegion();
        if ($usage === null || $region === null) {
            return null;
        }

        $statement = $mapper->getStatement($relation->getSelectId());
        if ($statement === null || $statement->getKind() !== StatementIr::KIND_SELECT || $statement->isStream()) {
            return null;
        }

        $targetResultMapId = $statement->getResultMapId();
        if ($targetResultMapId === null) {
            return null;
        }
        $targetResultMap = $mapper->getResultMap($targetResultMapId);
        if ($targetResultMap === null) {
            return null;
        }
        if (!$this->supportsCachedCollectionTarget($targetResultMap)) {
            return null;
        }

        $paramOrder = $this->resolveCacheParamOrder($statement, $relation);

        return [
            'relationId' => ltrim($ownerMap->getType(), '\\') . '::' . $relation->getProperty(),
            'usage' => $usage,
            'region' => $region,
            'idColumns' => $this->context->resultMapIdColumns($targetResultMap),
            'ownerType' => ltrim($ownerMap->getType(), '\\'),
            'targetType' => ltrim($targetResultMap->getType(), '\\'),
            'paramOrder' => $paramOrder,
            'paramColumns' => $this->resolveParamColumns($relation, $paramOrder),
            'ownerProperties' => $this->resolveOwnerProperties($mapper, $ownerMap, $relation, $paramOrder),
            'ownerLookup' => $this->resolveResultMapLookup($mapper, $ownerMap),
            'targetProperties' => $this->resolveTargetProperties($mapper, $targetResultMap, $relation, $paramOrder),
            'targetLookup' => $this->resolveResultMapLookup($mapper, $targetResultMap),
        ];
    }

    private function supportsCachedCollectionTarget(ResultMapIr $targetResultMap): bool
    {
        foreach (array_merge($targetResultMap->getAssociations(), $targetResultMap->getCollections()) as $relation) {
            if ($relation->getSelectId() === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function resolveCacheParamOrder(StatementIr $statement, RelationMapIr $relation): array
    {
        $paramMap = $relation->getSelectParamMap();
        $order = $this->context->orderedParams($statement);
        if ($paramMap === null) {
            if (count($order) !== 1) {
                throw new \RuntimeException(
                    "Collection cache relation '{$relation->getProperty()}' requires select with single parameter."
                );
            }
            return $order;
        }

        $ordered = [];
        foreach ($order as $name) {
            if (array_key_exists($name, $paramMap)) {
                $ordered[] = $name;
            }
        }
        if (count($ordered) !== count($paramMap)) {
            throw new \RuntimeException(
                "Collection cache relation '{$relation->getProperty()}' parameter mapping is incomplete."
            );
        }

        return $ordered;
    }

    /**
     * @param string[] $paramOrder
     * @return array<string, string>
     */
    private function resolveParamColumns(RelationMapIr $relation, array $paramOrder): array
    {
        $paramMap = $relation->getSelectParamMap();
        if ($paramMap === null) {
            if (count($paramOrder) !== 1) {
                return [];
            }

            $column = $relation->getSelectColumn();
            if (!is_string($column) || $column === '') {
                return [];
            }

            return [$paramOrder[0] => $column];
        }

        $columns = [];
        foreach ($paramOrder as $paramName) {
            $column = $paramMap[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return [];
            }
            $columns[$paramName] = $column;
        }

        return $columns;
    }

    /**
     * @param string[] $paramOrder
     * @return array<string, string>|null
     */
    private function resolveOwnerProperties(
        MapperIr $mapper,
        ResultMapIr $ownerMap,
        RelationMapIr $relation,
        array $paramOrder
    ): ?array {
        return $this->resolveRelationKeyProperties(
            $mapper,
            $ownerMap,
            $relation,
            $paramOrder
        );
    }

    /**
     * @param string[] $paramOrder
     * @return array<string, string>|null
     */
    private function resolveTargetProperties(
        MapperIr $mapper,
        ResultMapIr $targetMap,
        RelationMapIr $relation,
        array $paramOrder
    ): ?array {
        return $this->resolveRelationKeyProperties(
            $mapper,
            $targetMap,
            $relation,
            $paramOrder
        );
    }

    /**
     * @param string[] $paramOrder
     * @return array<string, string>|null
     */
    private function resolveRelationKeyProperties(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        RelationMapIr $relation,
        array $paramOrder
    ): ?array {
        $columnProperties = $this->resultMapCacheColumnProperties($mapper, $resultMap);
        $paramMap = $relation->getSelectParamMap();

        if ($paramMap === null) {
            if (count($paramOrder) !== 1) {
                return null;
            }

            $column = $relation->getSelectColumn();
            if ($column === null || $column === '') {
                return null;
            }

            $property = $this->resolveRelationParamProperty($resultMap, $columnProperties, $paramOrder[0], $column);
            if (!is_string($property) || $property === '') {
                return null;
            }

            return [$paramOrder[0] => $property];
        }

        $properties = [];
        foreach ($paramOrder as $paramName) {
            $column = $paramMap[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $property = $this->resolveRelationParamProperty($resultMap, $columnProperties, $paramName, $column);
            if (!is_string($property) || $property === '') {
                return null;
            }

            $properties[$paramName] = $property;
        }

        return $properties;
    }

    /**
     * @param array<string, string> $columnProperties
     */
    private function resolveRelationParamProperty(
        ResultMapIr $resultMap,
        array $columnProperties,
        string $paramName,
        string $column
    ): ?string {
        $direct = $columnProperties[$column] ?? null;
        if (is_string($direct) && $direct !== '') {
            return $direct;
        }

        $typePrefixCamel = lcfirst($this->context->classShortName($resultMap->getType()));
        $typePrefixSnake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $this->context->classShortName($resultMap->getType())) ?? '');

        $tokens = [$column, $paramName];
        foreach ([[$column, $typePrefixSnake], [$paramName, $typePrefixCamel]] as [$token, $prefix]) {
            if (!is_string($prefix) || $prefix === '') {
                continue;
            }
            if (str_starts_with($token, $prefix . '_')) {
                $tokens[] = substr($token, strlen($prefix) + 1);
            }
            if (str_starts_with($token, $prefix) && strlen($token) > strlen($prefix)) {
                $tail = substr($token, strlen($prefix));
                $tokens[] = lcfirst($tail);
            }
        }

        foreach ($tokens as $token) {
            if (!is_string($token) || $token === '') {
                continue;
            }
            $property = WriteMapPropertyMatcher::propertyForToken($columnProperties, $token);
            if (is_string($property) && $property !== '') {
                return $property;
            }
        }

        return null;
    }

    /**
     * @return list<array{statementId:string, mutationType:string, batchParam:?string}>
     */
    private function relationMutationStatements(MapperIr $mapper, RelationMapIr $relation): array
    {
        $statements = [
            ['statementId' => $relation->getLinkId(), 'mutationType' => 'link', 'batchParam' => null],
            ['statementId' => $relation->getUnlinkId(), 'mutationType' => 'unlink', 'batchParam' => null],
            ['statementId' => $relation->getUnlinkByOwnerId(), 'mutationType' => 'unlink_by_owner', 'batchParam' => null],
            ['statementId' => $relation->getOrphanRemovalByOwnerId(), 'mutationType' => 'orphan_removal_by_owner', 'batchParam' => null],
            ['statementId' => $relation->getDetachId(), 'mutationType' => 'detach', 'batchParam' => null],
            [
                'statementId' => $relation->getInsertBatchId(),
                'mutationType' => 'insert_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getInsertBatchId(),
                    $relation->getInsertBatchParam()
                ),
            ],
            [
                'statementId' => $relation->getUpdateBatchId(),
                'mutationType' => 'update_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getUpdateBatchId(),
                    $relation->getUpdateBatchParam()
                ),
            ],
            [
                'statementId' => $relation->getDetachBatchId(),
                'mutationType' => 'detach_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getDetachBatchId(),
                    $relation->getDetachBatchParam()
                ),
            ],
            [
                'statementId' => $relation->getDeleteBatchId(),
                'mutationType' => 'delete_batch',
                'batchParam' => $this->resolveRelationBatchParamName(
                    $mapper,
                    $relation->getDeleteBatchId(),
                    $relation->getDeleteBatchParam()
                ),
            ],
        ];

        $result = [];
        $seen = [];
        foreach ($statements as $statement) {
            $statementId = $statement['statementId'];
            if ($statementId === null || $statementId === '' || isset($seen[$statementId])) {
                continue;
            }

            $seen[$statementId] = true;
            $result[] = [
                'statementId' => $statementId,
                'mutationType' => $statement['mutationType'],
                'batchParam' => $statement['batchParam'],
            ];
        }

        return $result;
    }

    private function resolveRelationBatchParamName(
        MapperIr $mapper,
        ?string $statementId,
        ?string $explicitParam
    ): ?string {
        if ($statementId === null || $statementId === '') {
            return null;
        }
        if (is_string($explicitParam) && $explicitParam !== '') {
            return $explicitParam;
        }

        $statement = $mapper->getStatement($statementId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown statement '{$statementId}' for relation batch cache plan.");
        }

        $orderedParams = $this->context->orderedParams($statement);
        if (count($orderedParams) !== 1) {
            return null;
        }

        return $orderedParams[0];
    }

    private function requireTargetMapId(MapperIr $mapper, RelationMapIr $relation): string
    {
        $selectId = $relation->getSelectId();
        if ($selectId === null || $selectId === '') {
            throw new \RuntimeException("Collection cache relation '{$relation->getProperty()}' requires select statement.");
        }

        $statement = $mapper->getStatement($selectId);
        if ($statement === null) {
            throw new \RuntimeException("Unknown select statement '{$selectId}' for relation '{$relation->getProperty()}'.");
        }

        $resultMapId = $statement->getResultMapId();
        if ($resultMapId === null || $resultMapId === '') {
            throw new \RuntimeException("Collection cache relation '{$relation->getProperty()}' select '{$selectId}' requires resultMap.");
        }

        return $resultMapId;
    }

    /**
     * @return array{
     *   statementId:string,
     *   paramOrder:string[],
     *   paramColumns:array<string, string>
     * }|null
     */
    private function resolveResultMapLookup(MapperIr $mapper, ResultMapIr $resultMap): ?array
    {
        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        foreach ($mapper->getStatements() as $statement) {
            if (!$this->statementSupportsTargetLookup($statement, $resultMap)) {
                continue;
            }

            $paramColumns = $this->matchTargetLookupParams($statement, $idColumns, $idProperties);
            if ($paramColumns === null) {
                continue;
            }

            return [
                'statementId' => $statement->getId(),
                'paramOrder' => $this->context->orderedParams($statement),
                'paramColumns' => $paramColumns,
            ];
        }

        return null;
    }

    private function statementSupportsTargetLookup(StatementIr $statement, ResultMapIr $targetMap): bool
    {
        if ($statement->getKind() !== StatementIr::KIND_SELECT) {
            return false;
        }
        if ($statement->getResultMapId() !== $targetMap->getId()) {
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
    private function matchTargetLookupParams(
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
            if (!is_string($property) || $property === '') {
                return null;
            }

            $match = null;
            foreach (array_values(array_unique([$property, $column])) as $candidate) {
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

        $paramColumns = [];
        foreach ($idColumns as $idx => $column) {
            $paramName = $mappedParams[$idx] ?? null;
            if (!is_string($paramName) || $paramName === '') {
                return null;
            }

            $paramColumns[$paramName] = $column;
        }

        return $paramColumns;
    }

    /**
     * @return string[]
     */
    private function resultMapCrudStatementIds(ResultMapIr $resultMap): array
    {
        $ids = array_merge($resultMap->getInsertIds(), $resultMap->getUpdateIds(), $resultMap->getDeleteIds());
        $result = [];
        foreach ($ids as $id) {
            if ($id === '' || in_array($id, $result, true)) {
                continue;
            }
            $result[] = $id;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function resultMapColumnProperties(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $properties = [];
        foreach ($resultMap->getFields() as $field) {
            $properties[$field->getColumn()] = $field->getProperty();
        }
        foreach ($resultMap->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $properties[$prefix . $field->getColumn()] = $embeddable->getProperty() . '.' . $field->getProperty();
            }
        }

        return $properties;
    }

    /**
     * @return array<string, string>
     */
    private function resultMapWriteMapColumnProperties(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $type = ltrim($resultMap->getType(), '\\');
        $properties = [];
        $ambiguous = [];

        foreach ($this->resultMapCrudStatementIds($resultMap) as $statementId) {
            $statement = $mapper->getStatement($statementId);
            if ($statement === null) {
                continue;
            }

            $writeMapId = $statement->getWriteMapId();
            if ($writeMapId === null || $writeMapId === '') {
                continue;
            }

            $writeMap = $mapper->getWriteMap($writeMapId);
            if ($writeMap === null || ltrim($writeMap->getType(), '\\') !== $type) {
                continue;
            }

            foreach ($this->writeMapColumnProperties($mapper, $writeMap) as $column => $property) {
                if (isset($ambiguous[$column])) {
                    continue;
                }

                $existing = $properties[$column] ?? null;
                if ($existing === null) {
                    $properties[$column] = $property;
                    continue;
                }

                if ($existing !== $property) {
                    unset($properties[$column]);
                    $ambiguous[$column] = true;
                }
            }
        }

        return $properties;
    }

    /**
     * @return array<string, string>
     */
    private function resultMapCacheColumnProperties(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $properties = $this->resultMapColumnProperties($mapper, $resultMap);
        $writeMapProperties = $this->resultMapWriteMapColumnProperties($mapper, $resultMap);
        $ambiguous = [];

        foreach ($writeMapProperties as $column => $property) {
            if (isset($ambiguous[$column])) {
                continue;
            }

            $existing = $properties[$column] ?? null;
            if ($existing === null) {
                $properties[$column] = $property;
                continue;
            }

            if ($existing !== $property) {
                unset($properties[$column]);
                $ambiguous[$column] = true;
            }
        }

        return $properties;
    }

    /**
     * @return array<string, string>
     */
    private function writeMapColumnProperties(MapperIr $mapper, WriteMapIr $writeMap): array
    {
        $properties = [];
        foreach ($writeMap->getFields() as $field) {
            $properties[$field->getColumn()] = $field->getProperty();
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }

            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $properties[$prefix . $field->getColumn()] = $embeddable->getProperty() . '.' . $field->getProperty();
            }
        }

        return $properties;
    }
}
