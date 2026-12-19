<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\CollectionCachePlan;
use Archetype\Codegen\Generator\Planner\WriteMapColumnPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

/**
 * @phpstan-import-type RelationMutation from CollectionCachePlan
 * @phpstan-import-type ResultMapLookup from CollectionCachePlan
 */
final class L2CollectionCacheContractValidator
{
    public function __construct(
        private readonly GeneratorContext $context,
        private readonly CollectionKeyResolver $keys = new CollectionKeyResolver(),
    ) {}

    public function assertStatementContracts(MapperIr $mapper, CollectionCachePlan $cache): void
    {
        if ($cache->relations === []) {
            return;
        }

        $this->assertOwnerCrudContracts($mapper, $cache);
        $this->assertRelationMutationContracts($mapper, $cache);
        $this->assertTargetCrudContracts($mapper, $cache);
    }

    private function assertOwnerCrudContracts(MapperIr $mapper, CollectionCachePlan $cache): void
    {
        foreach ($cache->ownerCrudByStatement as $statementId => $bindings) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($bindings as ['relationId' => $relationId, 'mapId' => $ownerMapId]) {
                $plan = $cache->relations[$relationId];
                $ownerMap = $mapper->getResultMap($ownerMapId);
                if (!$ownerMap instanceof ResultMapIr) {
                    throw new \RuntimeException("Unknown owner resultMap id: {$ownerMapId}");
                }

                $paramOrder = $plan['paramOrder'];
                $paramColumns = $plan['paramColumns'];
                $ownerProperties = $plan['ownerProperties'];
                $ownerLookup = $plan['ownerLookup'];
                $currentSupported = $this->canResolveStatementResultMapArgs(
                    $mapper,
                    $statement,
                    $ownerMap,
                    $paramOrder,
                    $ownerProperties
                );

                if ($statement->getKind() === StatementIr::KIND_INSERT) {
                    if (!$currentSupported) {
                        $this->failCollectionCacheMutation($statement, $relationId, 'owner insert key recovery');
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
                            && $this->keys->updateKeyFields(
                                $mapper, $ownerMap, [$statement], $paramOrder, $paramColumns, $ownerProperties,
                            ) === null
                        )
                    ) {
                        $this->failCollectionCacheMutation($statement, $relationId, 'owner update without deterministic current key');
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
                    $this->failCollectionCacheMutation($statement, $relationId, 'owner CRUD fallback');
                }
            }
        }
    }

    private function assertRelationMutationContracts(MapperIr $mapper, CollectionCachePlan $cache): void
    {
        foreach ($cache->mutationsByStatement as $statementId => $plans) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($plans as $plan) {
                $relationId = $plan['relationId'];
                $mutationType = $plan['mutationType'];
                $batchParam = $plan['batchParam'] ?? '';

                if ($batchParam !== '') {
                    $this->assertBatchRelationMutationContract($mapper, $statement, $plan);
                    continue;
                }

                $paramOrder = $plan['paramOrder'];
                $ownerProperties = $plan['ownerProperties'];
                $targetProperties = $plan['targetProperties'];
                $targetLookup = $plan['targetLookup'];

                $supported = false;

                $ownerMapId = $plan['ownerMapId'];
                $ownerMap = $mapper->getResultMap($ownerMapId);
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
                    $targetMapId = $plan['targetMapId'];
                    $targetMap = $mapper->getResultMap($targetMapId);
                    if ($targetMap instanceof ResultMapIr) {
                        $supported = $this->canResolveStatementTargetArgs(
                            $mapper,
                            $statement,
                            $targetMap,
                            $paramOrder,
                            $targetProperties,
                            $plan['paramColumns']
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
                    $this->failCollectionCacheMutation($statement, $relationId, "relation mutation '{$mutationType}' key recovery");
                }
            }
        }
    }

    /** @param RelationMutation $plan */
    private function assertBatchRelationMutationContract(MapperIr $mapper, StatementIr $statement, array $plan): void
    {
        $relationId = $plan['relationId'];
        $mutationType = $plan['mutationType'];
        $paramColumns = $plan['paramColumns'];
        $targetProperties = $plan['targetProperties'];
        $targetLookup = $plan['targetLookup'];

        $currentSupported = is_array($targetProperties);
        $lookupSupported = $mutationType !== 'link'
            && $mutationType !== 'insert_batch'
            && $this->canResolveObjectLookupOldArgs($targetLookup);

        if ($mutationType === 'update_batch') {
            $targetMapId = $plan['targetMapId'];
            $targetMap = $mapper->getResultMap($targetMapId);
            $stableCurrentKey = $targetMap instanceof ResultMapIr
                ? !$this->keys->mutates(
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
                    $statement,
                    $relationId,
                    "relation mutation '{$mutationType}' key recovery"
                );
            }
            return;
        }

        if ($currentSupported || $lookupSupported) {
            return;
        }

        $this->failCollectionCacheMutation($statement, $relationId, "relation mutation '{$mutationType}' key recovery");
    }

    private function assertTargetCrudContracts(MapperIr $mapper, CollectionCachePlan $cache): void
    {
        foreach ($cache->targetCrudByStatement as $statementId => $bindings) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($bindings as ['relationId' => $relationId, 'mapId' => $targetMapId]) {
                $plan = $cache->relations[$relationId];
                $targetMap = $mapper->getResultMap($targetMapId);
                if (!$targetMap instanceof ResultMapIr) {
                    throw new \RuntimeException("Unknown target resultMap id: {$targetMapId}");
                }

                $paramOrder = $plan['paramOrder'];
                $paramColumns = $plan['paramColumns'];
                $targetProperties = $plan['targetProperties'];
                $targetLookup = $plan['targetLookup'];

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
                        $this->failCollectionCacheMutation($statement, $relationId, 'target insert key recovery');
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
                        $this->failCollectionCacheMutation($statement, $relationId, 'target update without deterministic current key');
                    }

                    if (
                        !$whereOldSupported
                        && !$lookupOldSupported
                        && $this->keys->updateKeyFields(
                            $mapper, $targetMap, [$statement], $paramOrder, $paramColumns, $targetProperties,
                        ) === null
                    ) {
                        $this->failCollectionCacheMutation($statement, $relationId, 'target update without deterministic current key');
                    }
                    continue;
                }

                if (
                    $statement->getKind() === StatementIr::KIND_DELETE
                    && !$currentSupported
                    && !$whereOldSupported
                    && !$lookupOldSupported
                ) {
                    $this->failCollectionCacheMutation($statement, $relationId, 'target CRUD fallback');
                }
            }
        }
    }

    /**
     * @param string[] $paramOrder
     * @param ?array<string,string> $properties
     */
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

        $signature = $statement->getMethodSignature();
        $statementParams = $statement->getParamOrder();
        $objectParam = $signature?->firstParameterOfClass($resultMap->getType());

        foreach ($paramOrder as $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return false;
            }

            if (
                $this->canResolveCollectionCacheResultMapParam(
                    $statementParams,
                    $signature,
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

    /**
     * @param string[] $paramOrder
     * @param ?array<string,string> $properties
     * @param array<string,string> $paramColumns
     */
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

        $signature = $statement->getMethodSignature();
        $statementParams = $statement->getParamOrder();
        $objectParam = $signature?->firstParameterOfClass($resultMap->getType());
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = WriteMapColumnPlanner::properties($mapper, $writeMap);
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
                    $signature,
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
                    $signature,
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

    /**
     * @param string[] $paramOrder
     * @param array<string,string> $paramColumns
     * @param ?array<string,string> $properties
     */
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
            foreach ($this->keys->previousParameters($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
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

    /** @param ?ResultMapLookup $targetLookup */
    private function canResolveStatementLookupOldArgs(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        ?array $targetLookup
    ): bool {
        if ($targetLookup === null) {
            return false;
        }

        $lookupParamOrder = $targetLookup['paramOrder'];
        $lookupParamColumns = $targetLookup['paramColumns'];
        if ($lookupParamOrder === [] || $lookupParamColumns === []) {
            return false;
        }

        $idColumns = $resultMap->getIdColumns();
        $idProperties = $resultMap->getIdProperties();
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

        $signature = $statement->getMethodSignature();
        $statementParams = $statement->getParamOrder();
        $objectParam = $signature?->firstParameterOfClass($resultMap->getType());

        foreach ($lookupParamOrder as $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return false;
            }

            $property = $columnToProperty[$idColumn] ?? null;
            if ($property === null) {
                return false;
            }

            if (
                !$this->canResolveCollectionCacheResultMapParam(
                    $statementParams,
                    $signature,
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

    /** @param ?ResultMapLookup $targetLookup */
    private function canResolveObjectLookupOldArgs(?array $targetLookup): bool
    {
        if ($targetLookup === null) {
            return false;
        }

        $lookupParamOrder = $targetLookup['paramOrder'];
        $lookupParamColumns = $targetLookup['paramColumns'];

        return $lookupParamOrder !== [] && count($lookupParamOrder) === count($lookupParamColumns);
    }

    /**
     * @param string[] $statementParams
     */
    private function canResolveCollectionCacheResultMapParam(
        array $statementParams,
        ?MethodSignatureIr $signature,
        ResultMapIr $resultMap,
        string $paramName,
        string $property,
        ?string $objectParam
    ): bool {
        if (
            in_array($paramName, $statementParams, true)
            && $this->canResolveDirectResultMapParam($signature, $resultMap, $paramName)
        ) {
            return true;
        }

        if (
            !str_contains($property, '.')
            && in_array($property, $statementParams, true)
            && $this->canResolveDirectResultMapParam($signature, $resultMap, $property)
        ) {
            return true;
        }

        return $objectParam !== null;
    }

    /**
     * @param string[] $statementParams
     * @param array<string,string> $writeMapColumns
     */
    private function canResolveTargetCrudStatementParam(
        array $statementParams,
        ?MethodSignatureIr $signature,
        ?string $objectParam,
        string $column,
        string $paramName,
        array $writeMapColumns,
        ?string $property = null
    ): bool {
        if (in_array($paramName, $statementParams, true) && $signature?->parameterClass($paramName) === null) {
            return true;
        }
        if (in_array($column, $statementParams, true) && $signature?->parameterClass($column) === null) {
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
            && $signature?->parameterClass($writeProperty) === null
        ) {
            return true;
        }

        return $objectParam !== null;
    }

    private function canResolveDirectResultMapParam(?MethodSignatureIr $signature, ResultMapIr $resultMap, string $paramName): bool
    {
        $typeName = $signature?->parameterClass($paramName);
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
        if (!in_array($token, $statement->getParamNames(), true)) {
            return false;
        }

        $signature = $statement->getMethodSignature();
        $root = $this->context->rootParamName($token);
        $typeName = $signature?->parameterClass($root);

        if ($root === $token) {
            if ($this->statementHasParam($statement, $root)) {
                return $typeName === null;
            }

            $objectParam = $signature?->firstParameterOfClass($resultMap->getType());
            if ($objectParam === null) {
                return false;
            }

            $writeProperty = WriteMapPropertyMatcher::propertyForToken(
                WriteMapColumnPlanner::properties($mapper, $this->resolveWriteMap($mapper, $statement)),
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
            WriteMapColumnPlanner::properties($mapper, $this->resolveWriteMap($mapper, $statement)),
            $property
        );
        if ($property === null) {
            return false;
        }

        return $this->statementHasParam($statement, $root);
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

    private function statementHasParam(StatementIr $statement, string $name): bool
    {
        return in_array($name, $statement->getParamOrder(), true);
    }

    private function requireStatement(MapperIr $mapper, string $statementId): StatementIr
    {
        $statement = $mapper->getStatement($statementId);
        if ($statement === null) {
            throw new \RuntimeException("Missing statement '{$statementId}'");
        }

        return $statement;
    }

    private function failCollectionCacheMutation(StatementIr $statement, string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}. Statement '{$statement->getId()}'."
        );
    }
}
