<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\CollectionCachePlan;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/**
 * @phpstan-import-type ResultMapLookup from CollectionCachePlan
 * @phpstan-import-type RelationConfig from CollectionCachePlan
 * @phpstan-import-type CrudBinding from CollectionCachePlan
 */
final class L2CollectionCachePlanner
{
    public function __construct(private readonly GeneratorContext $context) {}

    public function plan(MapperIr $mapper): CollectionCachePlan
    {
        $relations = $mutations = [];
        foreach ($mapper->getResultMaps() as $ownerMap) {
            foreach ($ownerMap->getCollections() as $relation) {
                if (!$relation->hasCache()) {
                    continue;
                }
                [$config, $targetId] = $this->resolveRelation($mapper, $ownerMap, $relation);
                $relationId = $config['relationId'];
                if (isset($relations[$relationId]) && $relations[$relationId] !== $config) {
                    throw new \RuntimeException("Conflicting collection cache config for relation '{$relationId}'.");
                }
                $relations[$relationId] = $config;

                // Distinct maps for one PHP type can share a cache but declare different writes.
                foreach ($this->relationMutationStatements($mapper, $relation) as $mutation) {
                    $mutations[$mutation['statementId']][] = [
                        'relationId' => $relationId,
                        'ownerMapId' => $ownerMap->getId(),
                        'targetMapId' => $targetId,
                        'mutationType' => $mutation['mutationType'],
                        'batchParam' => $mutation['batchParam'],
                        'paramOrder' => $config['paramOrder'],
                        'paramColumns' => $config['paramColumns'],
                        'ownerProperties' => $config['ownerProperties'],
                        'targetProperties' => $config['targetProperties'],
                        'targetLookup' => $config['targetLookup'],
                    ];
                }
            }
        }

        if ($relations === []) {
            return new CollectionCachePlan([], [], [], [], [], []);
        }

        // Each relation ID occurs once. Both indexes inherit its deterministic order.
        ksort($relations);
        $owners = $targets = [];
        foreach ($relations as $relationId => $config) {
            $owners[$config['ownerType']][] = $relationId;
            $targets[$config['targetType']][] = $relationId;
        }
        ksort($owners);
        ksort($targets);

        return new CollectionCachePlan(
            $relations,
            $owners,
            $targets,
            $this->crudByStatement($mapper, $owners),
            $this->crudByStatement($mapper, $targets),
            $this->orderByStatement($mutations),
        );
    }

    /**
     * @param array<string, list<string>> $idsByType
     * @return array<string, list<CrudBinding>>
     */
    private function crudByStatement(MapperIr $mapper, array $idsByType): array
    {
        $bindings = [];
        foreach ($mapper->getResultMaps() as $map) {
            $ids = $idsByType[ltrim($map->getType(), '\\')] ?? [];
            if ($ids === []) {
                continue;
            }
            foreach ($this->resultMapCrudStatementIds($map) as $statementId) {
                foreach ($ids as $relationId) {
                    $bindings[$statementId][] = ['relationId' => $relationId, 'mapId' => $map->getId()];
                }
            }
        }
        return $this->orderByStatement($bindings);
    }

    /**
     * @template T of array{relationId:string, ...}
     * @param array<string, list<T>> $byStatement
     * @return array<string, list<T>>
     */
    private function orderByStatement(array $byStatement): array
    {
        ksort($byStatement);
        foreach ($byStatement as $statementId => $entries) {
            if (count($entries) > 1) {
                usort($byStatement[$statementId], static fn(array $a, array $b): int => strcmp($a['relationId'], $b['relationId']));
            }
        }

        return $byStatement;
    }

    /** @return array{RelationConfig, string} */
    private function resolveRelation(MapperIr $mapper, ResultMapIr $ownerMap, RelationMapIr $relation): array
    {
        $selectId = $relation->getSelectId() ?? throw new \LogicException('Missing cache select');
        $statement = $mapper->getStatement($selectId) ?? throw new \LogicException("Unknown select '{$selectId}'");
        $targetId = $statement->getResultMapId() ?? throw new \LogicException("Missing resultMap for '{$selectId}'");
        $targetResultMap = $mapper->getResultMap($targetId) ?? throw new \LogicException("Unknown resultMap '{$targetId}'");
        $columns = $relation->selectColumns($statement);
        $paramOrder = array_keys($columns);
        $read = $mapper->getStatement($relation->getSelectBatchId() ?? $selectId)
            ?? throw new \LogicException("Missing collection select for '{$relation->getProperty()}'");

        return [[
            'client' => $read->getClient(),
            'relationId' => $relation->relationId($ownerMap->getType()),
            'usage' => $relation->getCacheUsage() ?? throw new \LogicException('Missing cache usage'),
            'region' => $relation->getCacheRegion() ?? throw new \LogicException('Missing cache region'),
            'idColumns' => $targetResultMap->getIdColumns(),
            'ownerType' => ltrim($ownerMap->getType(), '\\'),
            'targetType' => ltrim($targetResultMap->getType(), '\\'),
            'paramOrder' => $paramOrder,
            'paramColumns' => $columns,
            'ownerProperties' => $this->resolveRelationKeyProperties($mapper, $ownerMap, $columns),
            'ownerLookup' => $this->resolveResultMapLookup($mapper, $ownerMap),
            'targetProperties' => $this->resolveRelationKeyProperties($mapper, $targetResultMap, $columns),
            'targetLookup' => $this->resolveResultMapLookup($mapper, $targetResultMap, $read->getClient()),
        ], $targetId];
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>|null
     */
    private function resolveRelationKeyProperties(MapperIr $mapper, ResultMapIr $resultMap, array $columns): ?array
    {
        $columnProperties = $this->resultMapCacheColumnProperties($mapper, $resultMap);
        $properties = [];
        foreach ($columns as $paramName => $column) {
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
            if ($prefix === '') {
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
            if ($token === '') {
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

        $orderedParams = $statement->getParamOrder();
        if (count($orderedParams) !== 1) {
            return null;
        }

        return $orderedParams[0];
    }

    /** @return ResultMapLookup|null */
    private function resolveResultMapLookup(MapperIr $mapper, ResultMapIr $resultMap, ?string $client = null): ?array
    {
        $idColumns = $resultMap->getIdColumns();
        $idProperties = $resultMap->getIdProperties();
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return null;
        }

        foreach ($mapper->getStatements() as $statement) {
            if ($client !== null && $statement->getClient() !== $client) {
                continue;
            }
            if (!$this->statementSupportsTargetLookup($statement, $resultMap)) {
                continue;
            }

            $paramColumns = $this->matchTargetLookupParams($statement, $idColumns, $idProperties);
            if ($paramColumns === null) {
                continue;
            }

            return [
                'statementId' => $statement->getId(),
                'paramOrder' => $statement->getParamOrder(),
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
        if ($statement->getLockMode() !== null) {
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
        $paramNames = $statement->getParamOrder();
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

            foreach (WriteMapColumnPlanner::properties($mapper, $writeMap) as $column => $property) {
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
}
