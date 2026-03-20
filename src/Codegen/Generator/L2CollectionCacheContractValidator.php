<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class L2CollectionCacheContractValidator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly L2CollectionCachePlanner $planner
    ) {
    }

    public function assertDeterministicMutationContracts(MapperIr $mapper): void
    {
        if (!$this->planner->usesCollectionCache($mapper)) {
            return;
        }

        $this->assertOwnerCrudContracts($mapper);
        $this->assertRelationMutationContracts($mapper);
        $this->assertTargetCrudContracts($mapper);
        $this->assertWriteGraphContracts($mapper);
    }

    private function assertOwnerCrudContracts(MapperIr $mapper): void
    {
        foreach ($this->planner->buildOwnerCrudRelationConfigsByStatementId($mapper) as $statementId => $plans) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($plans as $plan) {
                $relationId = $plan['relationId'];
                $ownerMapId = $plan['ownerMapId'] ?? null;
                $ownerMap = is_string($ownerMapId) ? $mapper->getResultMap($ownerMapId) : null;
                if (!$ownerMap instanceof ResultMapIr) {
                    throw new \RuntimeException("Unknown owner resultMap id: {$ownerMapId}");
                }

                $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
                $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
                $ownerProperties = is_array($plan['ownerProperties'] ?? null) ? $plan['ownerProperties'] : null;
                $ownerLookup = is_array($plan['ownerLookup'] ?? null) ? $plan['ownerLookup'] : null;
                $currentSupported = $this->canResolveStatementResultMapArgs(
                    $mapper,
                    $statement,
                    $ownerMap,
                    $paramOrder,
                    $ownerProperties
                );

                if ($statement->getKind() === StatementIr::KIND_INSERT) {
                    if (!$currentSupported) {
                        $this->failCollectionCacheMutation($relationId, 'owner insert key recovery');
                    }
                    continue;
                }

                if ($statement->getKind() === StatementIr::KIND_UPDATE) {
                    $whereOldSupported = $this->canResolveStatementWhereOldArgs(
                        $mapper,
                        $statement,
                        $ownerMap,
                        $paramOrder,
                        $paramColumns,
                        $ownerProperties
                    );
                    $lookupOldSupported = $this->canResolveStatementLookupOldArgs(
                        $mapper,
                        $statement,
                        $ownerMap,
                        $ownerLookup
                    );

                    if (
                        !$currentSupported
                        || (
                            !$whereOldSupported
                            &&
                            !$lookupOldSupported
                            && !$this->ownerStatementCurrentKeyStable(
                                $mapper,
                                $statement,
                                $ownerMap,
                                $paramOrder,
                                $paramColumns,
                                $ownerProperties
                            )
                        )
                    ) {
                        $this->failCollectionCacheMutation($relationId, 'owner update without deterministic current key');
                    }
                    continue;
                }

                if (
                    $statement->getKind() === StatementIr::KIND_DELETE
                    && !$currentSupported
                    && !$this->canResolveStatementWhereOldArgs(
                        $mapper,
                        $statement,
                        $ownerMap,
                        $paramOrder,
                        $paramColumns,
                        $ownerProperties
                    )
                    && !$this->canResolveStatementLookupOldArgs($mapper, $statement, $ownerMap, $ownerLookup)
                ) {
                    $this->failCollectionCacheMutation($relationId, 'owner CRUD fallback');
                }
            }
        }
    }

    private function assertRelationMutationContracts(MapperIr $mapper): void
    {
        foreach ($this->planner->buildMutationRelationConfigsByStatementId($mapper) as $statementId => $plans) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($plans as $plan) {
                $relationId = $plan['relationId'];
                $mutationType = is_string($plan['mutationType'] ?? null) ? $plan['mutationType'] : '';
                $batchParam = is_string($plan['batchParam'] ?? null) ? $plan['batchParam'] : '';

                if ($batchParam !== '') {
                    $this->assertBatchRelationMutationContract($mapper, $statement, $plan);
                    continue;
                }

                $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
                $ownerProperties = is_array($plan['ownerProperties'] ?? null) ? $plan['ownerProperties'] : null;
                $targetProperties = is_array($plan['targetProperties'] ?? null) ? $plan['targetProperties'] : null;
                $targetLookup = is_array($plan['targetLookup'] ?? null) ? $plan['targetLookup'] : null;

                $supported = false;

                $ownerMapId = $plan['ownerMapId'] ?? null;
                $ownerMap = is_string($ownerMapId) ? $mapper->getResultMap($ownerMapId) : null;
                if ($ownerMap instanceof ResultMapIr) {
                    $supported = $this->canResolveStatementResultMapArgs(
                        $mapper,
                        $statement,
                        $ownerMap,
                        $paramOrder,
                        $ownerProperties
                    );
                }

                if (!$supported) {
                    $targetMapId = $plan['targetMapId'] ?? null;
                    $targetMap = is_string($targetMapId) ? $mapper->getResultMap($targetMapId) : null;
                    if ($targetMap instanceof ResultMapIr) {
                        $supported = $this->canResolveStatementTargetArgs(
                            $mapper,
                            $statement,
                            $targetMap,
                            $paramOrder,
                            $targetProperties,
                            is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : []
                        );

                        if (!$supported && $mutationType !== 'link') {
                            $supported = $this->canResolveStatementLookupOldArgs(
                                $mapper,
                                $statement,
                                $targetMap,
                                $targetLookup
                            );
                        }
                    }
                }

                if (!$supported) {
                    $this->failCollectionCacheMutation($relationId, "relation mutation '{$mutationType}' key recovery");
                }
            }
        }
    }

    private function assertBatchRelationMutationContract(MapperIr $mapper, StatementIr $statement, array $plan): void
    {
        $relationId = $plan['relationId'];
        $mutationType = is_string($plan['mutationType'] ?? null) ? $plan['mutationType'] : '';
        $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
        $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
        $targetProperties = is_array($plan['targetProperties'] ?? null) ? $plan['targetProperties'] : null;
        $targetLookup = is_array($plan['targetLookup'] ?? null) ? $plan['targetLookup'] : null;

        $currentSupported = is_array($targetProperties);
        $lookupSupported = $mutationType !== 'link'
            && $mutationType !== 'insert_batch'
            && $this->canResolveObjectLookupOldArgs($targetLookup);

        if ($mutationType === 'update_batch') {
            $targetMapId = $plan['targetMapId'] ?? null;
            $targetMap = is_string($targetMapId) ? $mapper->getResultMap($targetMapId) : null;
            $stableCurrentKey = $targetMap instanceof ResultMapIr
                ? $this->batchUpdateCurrentKeyStable(
                    $mapper,
                    $statement,
                    $targetMap,
                    $paramColumns,
                    $targetProperties
                )
                : false;
            $supported = ($currentSupported && $lookupSupported)
                || ($stableCurrentKey && ($currentSupported || $lookupSupported));
            if (!$supported) {
                $this->failCollectionCacheMutation(
                    $relationId,
                    "relation mutation '{$mutationType}' key recovery"
                );
            }
            return;
        }

        if ($currentSupported || $lookupSupported) {
            return;
        }

        $this->failCollectionCacheMutation($relationId, "relation mutation '{$mutationType}' key recovery");
    }

    private function assertTargetCrudContracts(MapperIr $mapper): void
    {
        foreach ($this->planner->buildTargetCrudRelationConfigsByStatementId($mapper) as $statementId => $plans) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($plans as $plan) {
                $relationId = $plan['relationId'];
                $targetMapId = $plan['targetMapId'] ?? null;
                $targetMap = is_string($targetMapId) ? $mapper->getResultMap($targetMapId) : null;
                if (!$targetMap instanceof ResultMapIr) {
                    throw new \RuntimeException("Unknown target resultMap id: {$targetMapId}");
                }

                $paramOrder = is_array($plan['paramOrder'] ?? null) ? $plan['paramOrder'] : [];
                $paramColumns = is_array($plan['paramColumns'] ?? null) ? $plan['paramColumns'] : [];
                $targetProperties = is_array($plan['targetProperties'] ?? null) ? $plan['targetProperties'] : null;
                $targetLookup = is_array($plan['targetLookup'] ?? null) ? $plan['targetLookup'] : null;

                $currentSupported = $this->canResolveStatementTargetArgs(
                    $mapper,
                    $statement,
                    $targetMap,
                    $paramOrder,
                    $targetProperties,
                    $paramColumns
                );

                if ($statement->getKind() === StatementIr::KIND_INSERT) {
                    if (!$currentSupported) {
                        $this->failCollectionCacheMutation($relationId, 'target insert key recovery');
                    }
                    continue;
                }

                $whereOldSupported = $this->canResolveStatementWhereOldArgs(
                    $mapper,
                    $statement,
                    $targetMap,
                    $paramOrder,
                    $paramColumns,
                    $targetProperties
                );
                $lookupOldSupported = $this->canResolveStatementLookupOldArgs(
                    $mapper,
                    $statement,
                    $targetMap,
                    $targetLookup
                );

                if ($statement->getKind() === StatementIr::KIND_UPDATE) {
                    if (!$currentSupported) {
                        $this->failCollectionCacheMutation($relationId, 'target update without deterministic current key');
                    }

                    if (
                        !$whereOldSupported
                        && !$lookupOldSupported
                        && !$this->targetStatementCurrentKeyStable(
                            $mapper,
                            $statement,
                            $targetMap,
                            $paramOrder,
                            $paramColumns,
                            $targetProperties
                        )
                    ) {
                        $this->failCollectionCacheMutation($relationId, 'target update without deterministic current key');
                    }
                    continue;
                }

                if (
                    $statement->getKind() === StatementIr::KIND_DELETE
                    && !$currentSupported
                    && !$whereOldSupported
                    && !$lookupOldSupported
                ) {
                    $this->failCollectionCacheMutation($relationId, 'target CRUD fallback');
                }
            }
        }
    }

    private function assertWriteGraphContracts(MapperIr $mapper): void
    {
        $relationConfigs = $this->planner->buildRelationConfigs($mapper);
        if ($relationConfigs === []) {
            return;
        }

        foreach ($mapper->getResultMaps() as $resultMap) {
            $type = ltrim($resultMap->getType(), '\\');

            if ($resultMap->getUpdateIds() !== []) {
                foreach ($relationConfigs as $relationId => $config) {
                    if (($config['ownerType'] ?? null) === $type) {
                        $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
                        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
                        $ownerLookup = is_array($config['ownerLookup'] ?? null) ? $config['ownerLookup'] : null;
                        if (
                            !$this->writeGraphWhereOldArgsSupported(
                                $mapper,
                                $resultMap,
                                $paramOrder,
                                $paramColumns,
                                is_array($config['ownerProperties'] ?? null) ? $config['ownerProperties'] : null
                            )
                            && !$this->canResolveObjectLookupOldArgs($ownerLookup)
                            &&
                            !$this->ownerWriteGraphCurrentKeyStable(
                                $mapper,
                                $resultMap,
                                $paramOrder,
                                $paramColumns,
                                is_array($config['ownerProperties'] ?? null) ? $config['ownerProperties'] : null
                            )
                        ) {
                            $this->failCollectionCacheMutation($relationId, 'write-graph owner current-key fallback');
                        }
                    }

                    if (($config['targetType'] ?? null) === $type) {
                        $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
                        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
                        $targetProperties = is_array($config['targetProperties'] ?? null) ? $config['targetProperties'] : null;
                        $targetLookup = is_array($config['targetLookup'] ?? null) ? $config['targetLookup'] : null;

                        if (
                            !$this->writeGraphWhereOldArgsSupported(
                                $mapper,
                                $resultMap,
                                $paramOrder,
                                $paramColumns,
                                $targetProperties
                            )
                            && !$this->canResolveObjectLookupOldArgs($targetLookup)
                            && !$this->targetWriteGraphCurrentKeyStable(
                                $mapper,
                                $resultMap,
                                $paramOrder,
                                $paramColumns,
                                $targetProperties
                            )
                        ) {
                            $this->failCollectionCacheMutation($relationId, 'write-graph target snapshot miss fallback');
                        }
                    }
                }
            }
        }
    }

    private function canResolveStatementResultMapArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        ?array $properties
    ): bool {
        if ($paramOrder === [] || !is_array($properties)) {
            return false;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));

        foreach ($paramOrder as $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return false;
            }

            if (
                $this->canResolveCollectionCacheResultMapParam(
                    $statementParams,
                    $paramTypes,
                    $resultMap,
                    $paramName,
                    $property,
                    $objectParam
                )
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function canResolveStatementTargetArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        ?array $properties,
        array $paramColumns
    ): bool {
        if ($paramOrder === []) {
            return false;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        $writeMapMatches = $writeMap !== null
            && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\');

        foreach ($paramOrder as $paramName) {
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return false;
            }

            if (
                is_string($property)
                && $property !== ''
                && $this->canResolveCollectionCacheResultMapParam(
                    $statementParams,
                    $paramTypes,
                    $resultMap,
                    $paramName,
                    $property,
                    $objectParam
                )
            ) {
                continue;
            }

            if (
                $this->canResolveTargetCrudStatementParam(
                    $statementParams,
                    $paramTypes,
                    $objectParam,
                    $column,
                    $paramName,
                    $writeMapMatches ? $writeMapColumns : [],
                    is_string($property) ? $property : null
                )
            ) {
                continue;
            }

            return false;
        }

        return true;
    }

    private function canResolveStatementWhereOldArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties = null
    ): bool {
        if ($paramOrder === []) {
            return false;
        }

        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return false;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $resolved = false;
            foreach ($this->findWhereParamTokens($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
                if (is_string($property) && $property !== '' && $this->isCurrentPropertyWhereToken($token, $property)) {
                    continue;
                }
                if ($this->canResolveStatementParamToken($mapper, $statement, $resultMap, $token)) {
                    $resolved = true;
                    break;
                }
            }

            if (!$resolved) {
                return false;
            }
        }

        return true;
    }

    private function canResolveStatementLookupOldArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        ?array $targetLookup
    ): bool {
        if ($targetLookup === null) {
            return false;
        }

        $lookupParamOrder = is_array($targetLookup['paramOrder'] ?? null) ? $targetLookup['paramOrder'] : [];
        $lookupParamColumns = is_array($targetLookup['paramColumns'] ?? null) ? $targetLookup['paramColumns'] : [];
        if ($lookupParamOrder === [] || $lookupParamColumns === []) {
            return false;
        }

        $idColumns = $this->context->resultMapIdColumns($resultMap);
        $idProperties = $this->context->resultMapIdProperties($resultMap);
        if ($idColumns === [] || count($idColumns) !== count($idProperties)) {
            return false;
        }

        $columnToProperty = [];
        foreach ($idColumns as $idx => $column) {
            $property = $idProperties[$idx] ?? null;
            if (!is_string($property) || $property === '') {
                return false;
            }
            $columnToProperty[$column] = $property;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));

        foreach ($lookupParamOrder as $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return false;
            }

            $property = $columnToProperty[$idColumn] ?? null;
            if (!is_string($property) || $property === '') {
                return false;
            }

            if (
                !$this->canResolveCollectionCacheResultMapParam(
                    $statementParams,
                    $paramTypes,
                    $resultMap,
                    $lookupParamName,
                    $property,
                    $objectParam
                )
            ) {
                return false;
            }
        }

        return true;
    }

    private function canResolveObjectLookupOldArgs(?array $targetLookup): bool
    {
        if ($targetLookup === null) {
            return false;
        }

        $lookupParamOrder = is_array($targetLookup['paramOrder'] ?? null) ? $targetLookup['paramOrder'] : [];
        $lookupParamColumns = is_array($targetLookup['paramColumns'] ?? null) ? $targetLookup['paramColumns'] : [];

        return $lookupParamOrder !== [] && count($lookupParamOrder) === count($lookupParamColumns);
    }

    private function ownerStatementCurrentKeyStable(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $ownerProperties
    ): bool {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE || $paramOrder === [] || !is_array($ownerProperties)) {
            return false;
        }

        if (!$statement->isDynamic()) {
            return !$this->statementMutatesCollectionKey(
                $mapper,
                $statement,
                $resultMap,
                $paramColumns,
                $ownerProperties
            );
        }

        return $this->statementHasParam($statement, 'fields')
            && $this->hasCollectionFieldsGuard($paramOrder, $paramColumns, $ownerProperties);
    }

    private function targetStatementCurrentKeyStable(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $targetProperties
    ): bool {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE || $paramOrder === []) {
            return false;
        }

        if (!$statement->isDynamic()) {
            return !$this->statementMutatesCollectionKey(
                $mapper,
                $statement,
                $resultMap,
                $paramColumns,
                $targetProperties
            );
        }

        return $this->statementHasParam($statement, 'fields')
            && $this->hasTargetFieldsGuard($mapper, $statement, $resultMap, $paramOrder, $paramColumns, $targetProperties);
    }

    private function batchUpdateCurrentKeyStable(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramColumns,
        ?array $targetProperties
    ): bool
    {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
            return false;
        }

        if (!$statement->isDynamic()) {
            return !$this->statementMutatesCollectionKey(
                $mapper,
                $statement,
                $resultMap,
                $paramColumns,
                $targetProperties
            );
        }

        return $this->statementHasParam($statement, 'fields');
    }

    private function ownerWriteGraphCurrentKeyStable(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $ownerProperties
    ): bool {
        if ($paramOrder === [] || !is_array($ownerProperties)) {
            return false;
        }

        foreach ($resultMap->getUpdateIds() as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId);
            if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                continue;
            }

            if (!$statement->isDynamic()) {
                if ($this->statementMutatesCollectionKey($mapper, $statement, $resultMap, $paramColumns, $ownerProperties)) {
                    return false;
                }
                continue;
            }

            if (
                !$this->statementHasParam($statement, 'fields')
                || !$this->hasCollectionFieldsGuard($paramOrder, $paramColumns, $ownerProperties)
            ) {
                return false;
            }
            continue;
        }

        return true;
    }

    private function targetWriteGraphCurrentKeyStable(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $targetProperties
    ): bool {
        if ($paramOrder === [] || !is_array($targetProperties)) {
            return false;
        }

        foreach ($resultMap->getUpdateIds() as $updateId) {
            $statement = $this->requireStatement($mapper, $updateId);
            if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                continue;
            }

            if (!$statement->isDynamic()) {
                if ($this->statementMutatesCollectionKey($mapper, $statement, $resultMap, $paramColumns, $targetProperties)) {
                    return false;
                }
                continue;
            }

            if (
                !$this->statementHasParam($statement, 'fields')
                || !$this->hasTargetFieldsGuard($mapper, $statement, $resultMap, $paramOrder, $paramColumns, $targetProperties)
            ) {
                return false;
            }
            continue;
        }

        return true;
    }

    private function writeGraphWhereOldArgsSupported(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties = null
    ): bool {
        if ($paramOrder === []) {
            return false;
        }

        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return false;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $resolved = false;
            foreach ($resultMap->getUpdateIds() as $updateId) {
                $statement = $this->requireStatement($mapper, $updateId);
                if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                    continue;
                }

                foreach ($this->findWhereParamTokens($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
                    if (is_string($property) && $property !== '' && $this->isCurrentPropertyWhereToken($token, $property)) {
                        continue;
                    }
                    if ($this->canResolveWriteGraphWhereToken($mapper, $statement, $resultMap, $token)) {
                        $resolved = true;
                        break 2;
                    }
                }
            }

            if (!$resolved) {
                return false;
            }
        }

        return true;
    }

    private function canResolveCollectionCacheResultMapParam(
        array $statementParams,
        array $paramTypes,
        ResultMapIr $resultMap,
        string $paramName,
        string $property,
        ?string $objectParam
    ): bool {
        if (
            in_array($paramName, $statementParams, true)
            && $this->canResolveDirectResultMapParam($paramTypes, $resultMap, $paramName)
        ) {
            return true;
        }

        if (
            !str_contains($property, '.')
            && in_array($property, $statementParams, true)
            && $this->canResolveDirectResultMapParam($paramTypes, $resultMap, $property)
        ) {
            return true;
        }

        return $objectParam !== null;
    }

    private function canResolveTargetCrudStatementParam(
        array $statementParams,
        array $paramTypes,
        ?string $objectParam,
        string $column,
        string $paramName,
        array $writeMapColumns,
        ?string $property = null
    ): bool {
        if (in_array($paramName, $statementParams, true) && ($paramTypes[$paramName] ?? null) === null) {
            return true;
        }
        if (in_array($column, $statementParams, true) && ($paramTypes[$column] ?? null) === null) {
            return true;
        }

        $writeProperty = $property;
        if (!is_string($writeProperty) || $writeProperty === '') {
            $writeProperty = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $column);
        }
        if (!is_string($writeProperty) || $writeProperty === '') {
            return false;
        }

        if (
            !str_contains($writeProperty, '.')
            && in_array($writeProperty, $statementParams, true)
            && ($paramTypes[$writeProperty] ?? null) === null
        ) {
            return true;
        }

        return $objectParam !== null;
    }

    private function canResolveDirectResultMapParam(array $paramTypes, ResultMapIr $resultMap, string $paramName): bool
    {
        $typeName = $paramTypes[$paramName] ?? null;
        if ($typeName === null) {
            return true;
        }

        return $typeName === ltrim($resultMap->getType(), '\\');
    }

    private function canResolveStatementParamToken(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $token
    ): bool {
        if (!in_array($token, $this->context->statementParamNames($statement), true)) {
            return false;
        }

        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $root = $this->context->rootParamName($token);
        $typeName = $paramTypes[$root] ?? null;

        if ($root === $token) {
            if (array_key_exists($root, $paramTypes)) {
                return $typeName === null;
            }

            $objectParam = $this->resolveTypedObjectParamName($paramTypes, ltrim($resultMap->getType(), '\\'));
            if ($objectParam === null) {
                return false;
            }

            $writeProperty = WriteMapPropertyMatcher::propertyForToken(
                $this->writeMapColumnPlan($mapper, $this->resolveWriteMap($mapper, $statement)),
                $token
            );
            return is_string($writeProperty) && $writeProperty !== '';
        }

        $property = substr($token, strlen($root) + 1);
        if ($property === '') {
            return false;
        }
        if ($typeName === ltrim($resultMap->getType(), '\\')) {
            return true;
        }

        $property = ResultMapTokenPropertyResolver::normalize(
            $resultMap,
            $this->writeMapColumnPlan($mapper, $this->resolveWriteMap($mapper, $statement)),
            $property
        );
        if ($property === null) {
            return false;
        }

        return array_key_exists($root, $paramTypes);
    }

    private function canResolveWriteGraphWhereToken(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $token
    ): bool {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            return false;
        }

        $entityClass = ltrim($resultMap->getType(), '\\');
        $entityParam = null;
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
            return false;
        }

        $root = $this->context->rootParamName($token);
        if ($root === $token) {
            if ($this->resultMapHasProperty($resultMap, $token)) {
                return true;
            }

            $writeProperty = WriteMapPropertyMatcher::propertyForToken(
                $this->writeMapColumnPlan($mapper, $this->resolveWriteMap($mapper, $statement)),
                $token
            );
            return is_string($writeProperty) && $writeProperty !== '';
        }

        if ($root !== $entityParam) {
            return false;
        }

        $property = substr($token, strlen($root) + 1);
        if ($property === '') {
            return false;
        }

        return ResultMapTokenPropertyResolver::normalizeOrOriginal(
            $resultMap,
            $this->writeMapColumnPlan($mapper, $this->resolveWriteMap($mapper, $statement)),
            $property
        ) !== null;
    }

    private function resolveMethodParamTypes(MapperIr $mapper, StatementIr $statement): array
    {
        $paramTypes = [];
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method !== null) {
            foreach ($method->getParameters() as $param) {
                $type = $param->getType();
                $paramTypes[$param->getName()] = $type instanceof \ReflectionNamedType && !$type->isBuiltin()
                    ? $this->normalizeClassName($type->getName())
                    : null;
            }
        }

        foreach ($this->context->orderedParams($statement) as $paramName) {
            if (!array_key_exists($paramName, $paramTypes)) {
                $paramTypes[$paramName] = null;
            }
        }

        return $paramTypes;
    }

    private function resolveTypedObjectParamName(array $paramTypes, string $className): ?string
    {
        foreach ($paramTypes as $paramName => $typeName) {
            if ($typeName === $className) {
                return $paramName;
            }
        }

        return null;
    }

    private function normalizeClassName(string $className): string
    {
        return ltrim($className, '\\');
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null || $writeMapId === '') {
            return null;
        }

        return $mapper->getWriteMap($writeMapId);
    }

    /**
     * @return array<string, string>
     */
    private function writeMapColumnPlan(MapperIr $mapper, ?WriteMapIr $writeMap): array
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
                $map[$prefix . $field->getColumn()] = $embeddable->getProperty() . '.' . $field->getProperty();
            }
        }

        return $map;
    }

    private function resultMapHasProperty(ResultMapIr $resultMap, string $property): bool
    {
        foreach ($resultMap->getFields() as $field) {
            if ($field->getProperty() === $property) {
                return true;
            }
        }

        return $resultMap->findEmbeddable($property) !== null;
    }

    private function statementHasParam(StatementIr $statement, string $name): bool
    {
        return in_array($name, $this->context->orderedParams($statement), true);
    }

    private function hasCollectionFieldsGuard(array $paramOrder, array $paramColumns, array $properties): bool
    {
        if ($paramOrder === []) {
            return false;
        }

        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            $property = $properties[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return false;
            }
            if (!is_string($property) || $property === '') {
                return false;
            }
        }

        return true;
    }

    private function hasTargetFieldsGuard(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $targetProperties
    ): bool {
        if ($paramOrder === []) {
            return false;
        }

        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && $this->normalizeClassName($writeMap->getType()) === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        }

        $names = [];
        foreach ($paramOrder as $paramName) {
            $names[$paramName] = true;

            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return false;
            }

            $names[$column] = true;

            $writeProperty = $writeMapColumns[$column] ?? null;
            if (is_string($writeProperty) && $writeProperty !== '') {
                $names[$writeProperty] = true;
            }

            $property = is_array($targetProperties) ? ($targetProperties[$paramName] ?? null) : null;
            if (is_string($property) && $property !== '') {
                $names[$property] = true;
            }
        }

        return $names !== [];
    }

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
     * @return array<string, mixed>
     */
    private function writeMapColumnsForResultMap(MapperIr $mapper, StatementIr $statement, ResultMapIr $resultMap): array
    {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap === null || $this->normalizeClassName($writeMap->getType()) !== ltrim($resultMap->getType(), '\\')) {
            return [];
        }

        return $this->writeMapColumnPlan($mapper, $writeMap);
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

        $result = [];
        foreach ($this->whereTokenCandidates($mapper, $statement, $resultMap, $column, $property) as $candidate) {
            $pattern = '/\b' . preg_quote($candidate, '/') . '\b\s*=\s*(?:#\{([^}]+)\}|:([A-Za-z_][A-Za-z0-9_.]*))/i';
            if (preg_match_all($pattern, $where, $tokens, \PREG_SET_ORDER) < 1) {
                continue;
            }

            foreach ($tokens as $match) {
                $token = $match[1] !== '' ? $match[1] : ($match[2] ?? '');
                if ($token === '' || isset($result[$token])) {
                    continue;
                }
                $result[$token] = true;
            }
        }

        return array_keys($result);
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
                foreach (WriteMapPropertyMatcher::columnsForProperty($this->writeMapColumnPlan($mapper, $writeMap), $property) as $candidate) {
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

    private function requireStatement(MapperIr $mapper, string $statementId): StatementIr
    {
        $statement = $mapper->getStatement($statementId);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$statementId}'");
        }

        return $statement;
    }

    private function failCollectionCacheMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }
}
