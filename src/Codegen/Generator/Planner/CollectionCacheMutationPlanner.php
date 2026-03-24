<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\CollectionKeyColumnCandidates;
use Archetype\Codegen\Generator\CollectionKeyMutationDetector;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\L2CollectionCachePlanner;
use Archetype\Codegen\Generator\StatementPatternSql;
use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

final class CollectionCacheMutationPlanner
{
    public function __construct(
        private readonly L2CollectionCachePlanner $cachePlanner,
        private readonly GeneratorContext $context,
    ) {}

    /**
     * Plan evictions for owner-side CRUD (single statement).
     *
     * @return array<string, CollectionCacheEvictionPlan> keyed by relationId
     */
    public function planCrudOwnerEvictions(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
    ): array {
        $configs = $this->cachePlanner->buildOwnerCrudRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($configs === []) {
            return [];
        }
        $allRelationConfigs = $this->cachePlanner->buildRelationConfigs($mapper);
        $plans = [];
        foreach ($configs as $config) {
            $relationId = $config['relationId'];
            $fullConfig = array_merge($allRelationConfigs[$relationId] ?? [], $config);
            $plans[$relationId] = $this->buildEvictionPlan(
                $mapper, $resultMap, $fullConfig,
                [$statement], null, $statement->getKind(),
            );
        }
        return $plans;
    }

    /**
     * Plan evictions for target-side CRUD (single statement).
     *
     * @return array<string, CollectionCacheEvictionPlan> keyed by relationId
     */
    public function planCrudTargetEvictions(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
    ): array {
        $configs = $this->cachePlanner->buildTargetCrudRelationConfigsByStatementId($mapper)[$statement->getId()] ?? [];
        if ($configs === []) {
            return [];
        }
        $allRelationConfigs = $this->cachePlanner->buildRelationConfigs($mapper);
        $plans = [];
        foreach ($configs as $config) {
            $relationId = $config['relationId'];
            $fullConfig = array_merge($allRelationConfigs[$relationId] ?? [], $config);
            $plans[$relationId] = $this->buildEvictionPlan(
                $mapper, $resultMap, $fullConfig,
                [$statement], null, $statement->getKind(),
            );
        }
        return $plans;
    }

    /**
     * Plan the exact emission path for a single write-graph relation eviction.
     *
     * The renderer resolves WHERE/lookup availability and reports it as booleans.
     * This method computes key stability (with fail-fast parity matching the
     * renderer's renderOwnerCollectionCurrentKeyStableExpr/renderTargetCollectionCurrentKeyStableExpr),
     * guard fields, and the exact emission path — the renderer only emits.
     *
     * @param array{
     *   relationId: string,
     *   paramOrder?: string[],
     *   paramColumns?: array<string, string>,
     *   ownerProperties?: array<string, string>,
     *   targetProperties?: array<string, string>,
     *   ownerLookup?: array,
     *   targetLookup?: array,
     * } $config
     */
    public function planWriteGraphEmission(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $config,
        bool $snapshotAvailable,
        bool $whereOldResolved,
        bool $lookupOldResolved,
        CrudSide $side,
        string $mutationKind,
        ?string $fieldsVar,
    ): WriteGraphEvictionPlan {
        $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
        $properties = $side === CrudSide::OWNER
            ? ($config['ownerProperties'] ?? null)
            : ($config['targetProperties'] ?? null);
        $propertiesArray = is_array($properties) ? $properties : [];

        [$mutatesKey, $guardFields] = $this->resolveWriteGraphKeyStability(
            $mapper, $resultMap, $paramOrder, $paramColumns, $propertiesArray, $fieldsVar,
        );

        $currentKeyMode = match (true) {
            !$mutatesKey && $guardFields === null => CurrentKeyMode::STABLE,
            $guardFields !== null => CurrentKeyMode::GUARDED,
            default => CurrentKeyMode::UNAVAILABLE,
        };

        $path = $this->resolveWriteGraphEmissionPath(
            $snapshotAvailable, $whereOldResolved, $lookupOldResolved,
            $side, $mutationKind, $currentKeyMode,
        );

        $this->validateWriteGraphEmissionPath(
            $path, $currentKeyMode, $config['relationId'] ?? '?', $side, $mutationKind,
        );

        return new WriteGraphEvictionPlan($path, $currentKeyMode, $guardFields);
    }

    /**
     * Plan the emission strategy for a direct batch relation mutation.
     *
     * Owns strategy selection only. Runtime per-item null guards and
     * key-set capture remain in the renderer.
     *
     * @param array{
     *   relationId: string,
     *   mutationType: string,
     *   paramColumns?: array<string, string>,
     *   targetProperties?: array<string, string>,
     * } $config
     */
    public function planBatchEmission(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
        bool $currentResolved,
        bool $lookupResolved,
        string $mutationType,
    ): BatchEmissionPlan {
        $relationId = $config['relationId'] ?? '?';

        if ($mutationType !== 'update_batch') {
            // Non-update: current wins over lookup; both null → fail
            if ($currentResolved) {
                return new BatchEmissionPlan(BatchEmissionPath::SINGLE_CURRENT);
            }
            if ($lookupResolved) {
                return new BatchEmissionPlan(BatchEmissionPath::SINGLE_LOOKUP);
            }
            throw new \RuntimeException(
                "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' is missing deterministic key recovery."
            );
        }

        // update_batch: check key stability for single-source paths
        $stableKey = $this->resolveBatchKeyStability($mapper, $statement, $resultMap, $config);

        // Exact branch priority: dual > stable-current > stable-lookup > fail
        if ($currentResolved && $lookupResolved) {
            return new BatchEmissionPlan(BatchEmissionPath::UPDATE_DUAL);
        }
        if ($stableKey && $currentResolved) {
            return new BatchEmissionPlan(BatchEmissionPath::UPDATE_STABLE_CURRENT);
        }
        if ($stableKey && $lookupResolved) {
            return new BatchEmissionPlan(BatchEmissionPath::UPDATE_STABLE_LOOKUP);
        }

        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' cannot prove deterministic invalidation."
        );
    }

    private function resolveBatchKeyStability(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
    ): bool {
        if ($statement->isDynamic()) {
            return false;
        }

        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
        $targetProperties = $config['targetProperties'] ?? null;

        return !$this->statementMutatesCollectionKey(
            $mapper, $statement, $resultMap, $paramColumns,
            is_array($targetProperties) ? $targetProperties : null,
        );
    }

    /**
     * Select the non-batch relation mutation recovery path.
     *
     * The renderer controls which sources get resolved (including the
     * mutationType !== 'link' gate on lookup). This method only selects
     * from the already-resolved sources.
     */
    public function planRelationMutationEmission(
        bool $ownerCurrentResolved,
        bool $targetCurrentResolved,
        bool $targetLookupResolved,
        string $mutationType,
        string $relationId,
    ): RelationMutationEmissionPath {
        if ($ownerCurrentResolved) {
            return RelationMutationEmissionPath::OWNER_CURRENT;
        }
        if ($targetCurrentResolved) {
            return RelationMutationEmissionPath::TARGET_CURRENT;
        }
        if ($targetLookupResolved) {
            return RelationMutationEmissionPath::TARGET_LOOKUP;
        }

        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic invalidation metadata for relation mutation '{$mutationType}' key recovery."
        );
    }

    /**
     * Plan owner CRUD current-key: explicit per-param source selection.
     *
     * Precedence (first match wins):
     * 1. paramName in statementParams + untyped → SCALAR_PARAM
     * 2. paramName in statementParams + typed entity → RESULT_MAP_OBJECT_READ
     * 3. property in statementParams (no dot) + untyped → SCALAR_PARAM
     * 4. property in statementParams (no dot) + typed entity → RESULT_MAP_OBJECT_READ
     * 5. objectParam exists → RESULT_MAP_OBJECT_READ
     *
     * @param string[] $paramOrder
     * @param array<string, string> $properties
     */
    public function planCrudOwnerCurrentKey(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $properties,
    ): ?CrudCurrentKeyPlan {
        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $entityType = ltrim($resultMap->getType(), '\\');
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, $entityType);

        $paramSources = [];
        foreach ($paramOrder as $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $source = $this->resolveOwnerCurrentKeySource(
                $statementParams, $paramTypes, $entityType, $objectParam,
                $paramName, $property,
            );
            if ($source === null) {
                return null;
            }
            $paramSources[] = ['paramName' => $paramName] + $source;
        }

        return new CrudCurrentKeyPlan($paramSources);
    }

    /**
     * Plan target CRUD current-key: explicit per-param source selection
     * with write-map fallback.
     *
     * Precedence (first match wins):
     * 1. paramName in statementParams + untyped → SCALAR_PARAM
     * 2. paramName in statementParams + typed entity + property set → RESULT_MAP_OBJECT_READ
     * 3. property in statementParams (no dot) + untyped → SCALAR_PARAM
     * 4. property in statementParams (no dot) + typed entity → RESULT_MAP_OBJECT_READ
     * 5. property set + objectParam → RESULT_MAP_OBJECT_READ
     * 6. column in statementParams + untyped → SCALAR_PARAM
     * 7. writeProperty (no dot) + in statementParams + untyped → SCALAR_PARAM
     * 8. writeProperty + objectParam → WRITE_MAP_OBJECT_READ
     *
     * @param string[] $paramOrder
     * @param array<string, string>|null $properties
     * @param array<string, string> $paramColumns
     */
    public function planCrudTargetCurrentKey(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        ?array $properties,
        array $paramColumns,
    ): ?CrudCurrentKeyPlan {
        $paramTypes = $this->resolveMethodParamTypes($mapper, $statement);
        $statementParams = $this->context->orderedParams($statement);
        $entityType = ltrim($resultMap->getType(), '\\');
        $objectParam = $this->resolveTypedObjectParamName($paramTypes, $entityType);
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        $writeMapMatches = $writeMap !== null
            && ltrim($writeMap->getType(), '\\') === $entityType;

        $paramSources = [];
        foreach ($paramOrder as $paramName) {
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $source = $this->resolveTargetCurrentKeySource(
                $statementParams, $paramTypes, $entityType, $objectParam,
                $paramName, is_string($property) && $property !== '' ? $property : null,
                $column, $writeMapMatches ? $writeMapColumns : [],
            );
            if ($source === null) {
                return null;
            }
            $paramSources[] = ['paramName' => $paramName] + $source;
        }

        return new CrudCurrentKeyPlan($paramSources);
    }

    /**
     * @return array{sourceKind: CrudCurrentKeySourceKind, sourceParam: string, property: ?string}|null
     */
    private function resolveOwnerCurrentKeySource(
        array $statementParams,
        array $paramTypes,
        string $entityType,
        ?string $objectParam,
        string $paramName,
        string $property,
    ): ?array {
        // 1-2: paramName in statement params
        if (in_array($paramName, $statementParams, true)) {
            $typeName = $paramTypes[$paramName] ?? null;
            if ($typeName === null) {
                return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $paramName, 'property' => null];
            }
            if ($typeName === $entityType) {
                return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $paramName, 'property' => $property];
            }
        }

        // 3-4: property as param name (no dot)
        if (!str_contains($property, '.') && in_array($property, $statementParams, true)) {
            $typeName = $paramTypes[$property] ?? null;
            if ($typeName === null) {
                return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $property, 'property' => null];
            }
            if ($typeName === $entityType) {
                return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $property, 'property' => $property];
            }
        }

        // 5: object param
        if ($objectParam !== null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $objectParam, 'property' => $property];
        }

        return null;
    }

    /**
     * @return array{sourceKind: CrudCurrentKeySourceKind, sourceParam: string, property: ?string}|null
     */
    private function resolveTargetCurrentKeySource(
        array $statementParams,
        array $paramTypes,
        string $entityType,
        ?string $objectParam,
        string $paramName,
        ?string $property,
        string $column,
        array $writeMapColumns,
    ): ?array {
        // 1: paramName untyped (works regardless of property)
        if (in_array($paramName, $statementParams, true) && ($paramTypes[$paramName] ?? null) === null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $paramName, 'property' => null];
        }

        // 2-5: property-based tier (only when property is set)
        if ($property !== null) {
            if (in_array($paramName, $statementParams, true) && ($paramTypes[$paramName] ?? null) === $entityType) {
                return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $paramName, 'property' => $property];
            }
            if (!str_contains($property, '.') && in_array($property, $statementParams, true)) {
                $typeName = $paramTypes[$property] ?? null;
                if ($typeName === null) {
                    return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $property, 'property' => null];
                }
                if ($typeName === $entityType) {
                    return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $property, 'property' => $property];
                }
            }
            if ($objectParam !== null) {
                return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $objectParam, 'property' => $property];
            }
        }

        // 6: column as scalar param
        if (in_array($column, $statementParams, true) && ($paramTypes[$column] ?? null) === null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $column, 'property' => null];
        }

        // 7-8: write-map property fallback
        $writeProperty = $property;
        if (!is_string($writeProperty) || $writeProperty === '') {
            $writeProperty = WriteMapPropertyMatcher::propertyForToken($writeMapColumns, $column);
        }
        if (!is_string($writeProperty) || $writeProperty === '') {
            return null;
        }

        if (!str_contains($writeProperty, '.') && in_array($writeProperty, $statementParams, true) && ($paramTypes[$writeProperty] ?? null) === null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $writeProperty, 'property' => null];
        }

        if ($objectParam !== null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::WRITE_MAP_OBJECT_READ, 'sourceParam' => $objectParam, 'property' => $writeProperty];
        }

        return null;
    }

    /**
     * @return array<string, ?string> paramName → typeName (null if untyped/builtin)
     */
    private function resolveMethodParamTypes(MapperIr $mapper, StatementIr $statement): array
    {
        $method = $this->context->getInterfaceMethod($mapper, $statement->getId());
        if ($method === null) {
            return [];
        }

        $paramTypes = [];
        foreach ($method->getParameters() as $param) {
            $paramType = $param->getType();
            if (!$paramType instanceof \ReflectionNamedType || $paramType->isBuiltin()) {
                $paramTypes[$param->getName()] = null;
                continue;
            }
            $paramTypes[$param->getName()] = ltrim($paramType->getName(), '\\');
        }

        return $paramTypes;
    }

    /**
     * @param array<string, ?string> $paramTypes
     */
    private function resolveTypedObjectParamName(array $paramTypes, string $normalizedType): ?string
    {
        foreach ($paramTypes as $name => $typeName) {
            if ($typeName === $normalizedType) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Plan CRUD WHERE old-key recovery for a single statement.
     *
     * Discovers and filters WHERE tokens per param. Returns null if any
     * param has zero usable tokens after filtering.
     *
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     */
    public function planCrudWhereOldRecovery(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
    ): ?WhereOldKeyPlan {
        $paramTokens = [];
        $statementId = $statement->getId();

        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $tuples = [];
            foreach ($this->findWhereParamTokens($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
                if (is_string($property) && $property !== '' && $this->isCurrentPropertyWhereToken($token, $property)) {
                    continue;
                }
                $tuples[] = ['statementId' => $statementId, 'token' => $token];
            }

            if ($tuples === []) {
                return null;
            }

            $paramTokens[$paramName] = $tuples;
        }

        return new WhereOldKeyPlan($paramTokens);
    }

    /**
     * Plan batch current-key discovery: validate param→property mapping.
     *
     * Parity-minimal validation:
     * - properties[param] must exist and be non-empty
     * - nested properties (has '.') require embeddable root + embeddableMap
     *
     * @param string[] $paramOrder
     * @param array<string, string>|null $properties
     */
    public function planCurrentKey(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        ?array $properties,
    ): ?CurrentKeyPlan {
        if (!is_array($properties)) {
            return null;
        }

        $paramProperties = [];
        foreach ($paramOrder as $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            if (str_contains($property, '.')) {
                [$root] = explode('.', $property, 2);
                $embeddable = $resultMap->findEmbeddable($root);
                if ($embeddable === null) {
                    return null;
                }
                $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
                if ($embeddableMap === null) {
                    return null;
                }
            }

            $paramProperties[$paramName] = $property;
        }

        return new CurrentKeyPlan($paramProperties);
    }

    /**
     * Plan batch lookup old-key recovery.
     *
     * Uses the batch statement's write-map for row candidates
     * (not merged from all update+delete like write-graph).
     *
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     * @param array{statementId?: string, paramOrder?: string[], paramColumns?: array<string, string>}|null $lookupConfig
     */
    public function planLookupOldRecovery(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        ?array $lookupConfig,
    ): ?LookupOldKeyPlan {
        if ($lookupConfig === null) {
            return null;
        }

        $lookupStatementId = is_string($lookupConfig['statementId'] ?? null) ? $lookupConfig['statementId'] : '';
        $lookupParamOrder = is_array($lookupConfig['paramOrder'] ?? null) ? $lookupConfig['paramOrder'] : [];
        $lookupParamColumns = is_array($lookupConfig['paramColumns'] ?? null) ? $lookupConfig['paramColumns'] : [];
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

        $lookupArgs = [];
        foreach ($lookupParamOrder as $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return null;
            }

            $entityProperty = $columnToProperty[$idColumn] ?? null;
            if (!is_string($entityProperty) || $entityProperty === '') {
                return null;
            }

            $lookupArgs[] = ['paramName' => $lookupParamName, 'property' => $entityProperty];
        }

        // Batch uses the batch statement's write-map only (not merged like write-graph)
        $writeMapColumns = $this->writeMapColumnsForResultMap($mapper, $statement, $resultMap);

        $rowCandidates = [];
        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $candidates = CollectionKeyColumnCandidates::forProperty(
                $mapper, $resultMap, $column,
                is_string($property) ? $property : null,
                $writeMapColumns,
            );

            $rowCandidates[$paramName] = $candidates;
        }

        return new LookupOldKeyPlan($lookupStatementId, $lookupArgs, $rowCandidates);
    }

    /**
     * Discover and filter WHERE old-key tokens for write-graph recovery.
     *
     * Returns a plan with per-param filtered token tuples (preserving
     * discovery order by updateId traversal and token order within each
     * statement), or null if any param has zero usable tokens.
     *
     * The renderer resolves these tokens to PHP expressions and applies
     * the expr-level ambiguity check (count !== 1 unique exprs → null).
     *
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     */
    public function planWriteGraphWhereOldRecovery(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
    ): ?WhereOldKeyPlan {
        $updateIds = $resultMap->getUpdateIds();
        if ($updateIds === []) {
            return null;
        }

        $paramTokens = [];

        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $tuples = [];
            foreach ($updateIds as $updateId) {
                $statement = $mapper->getStatement($updateId);
                if ($statement === null || $statement->getKind() !== StatementIr::KIND_UPDATE) {
                    continue;
                }

                foreach ($this->findWhereParamTokens($mapper, $statement, $resultMap, $column, is_string($property) ? $property : null) as $token) {
                    if (is_string($property) && $property !== '' && $this->isCurrentPropertyWhereToken($token, $property)) {
                        continue;
                    }
                    $tuples[] = ['statementId' => $updateId, 'token' => $token];
                }
            }

            if ($tuples === []) {
                return null;
            }

            $paramTokens[$paramName] = $tuples;
        }

        return new WhereOldKeyPlan($paramTokens);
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
     * Plan lookup old-key recovery for write-graph.
     *
     * Validates lookup config, maps lookup params to entity ID properties,
     * and pre-computes per-relation-param row candidates.
     * Returns null if lookup recovery is semantically unavailable.
     *
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     * @param array{statementId?: string, paramOrder?: string[], paramColumns?: array<string, string>}|null $lookupConfig
     */
    public function planWriteGraphLookupOldRecovery(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        ?array $lookupConfig,
    ): ?LookupOldKeyPlan {
        if ($lookupConfig === null) {
            return null;
        }

        $lookupStatementId = is_string($lookupConfig['statementId'] ?? null) ? $lookupConfig['statementId'] : '';
        $lookupParamOrder = is_array($lookupConfig['paramOrder'] ?? null) ? $lookupConfig['paramOrder'] : [];
        $lookupParamColumns = is_array($lookupConfig['paramColumns'] ?? null) ? $lookupConfig['paramColumns'] : [];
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

        $lookupArgs = [];
        foreach ($lookupParamOrder as $lookupParamName) {
            $idColumn = $lookupParamColumns[$lookupParamName] ?? null;
            if (!is_string($idColumn) || $idColumn === '') {
                return null;
            }

            $entityProperty = $columnToProperty[$idColumn] ?? null;
            if (!is_string($entityProperty) || $entityProperty === '') {
                return null;
            }

            $lookupArgs[] = ['paramName' => $lookupParamName, 'property' => $entityProperty];
        }

        $writeMapColumns = $this->resolveWriteGraphWriteMapColumns($mapper, $resultMap);

        $rowCandidates = [];
        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $candidates = CollectionKeyColumnCandidates::forProperty(
                $mapper, $resultMap, $column,
                is_string($property) ? $property : null,
                $writeMapColumns,
            );

            $rowCandidates[$paramName] = $candidates;
        }

        return new LookupOldKeyPlan($lookupStatementId, $lookupArgs, $rowCandidates);
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveWriteGraphWriteMapColumns(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $columns = [];
        foreach (array_merge($resultMap->getUpdateIds(), $resultMap->getDeleteIds()) as $statementId) {
            $statement = $mapper->getStatement($statementId);
            if ($statement === null) {
                continue;
            }
            foreach ($this->writeMapColumnsForResultMap($mapper, $statement, $resultMap) as $col => $entry) {
                $columns[$col] = $entry;
            }
        }
        return $columns;
    }

    private function resolveWriteGraphEmissionPath(
        bool $snapshotAvailable,
        bool $whereOldResolved,
        bool $lookupOldResolved,
        CrudSide $side,
        string $mutationKind,
        CurrentKeyMode $currentKeyMode,
    ): WriteGraphEmissionPath {
        if (!$snapshotAvailable) {
            if ($side === CrudSide::TARGET
                && $mutationKind === StatementIr::KIND_DELETE
                && $lookupOldResolved
            ) {
                return WriteGraphEmissionPath::NO_SNAPSHOT_DELETE_LOOKUP_DUAL;
            }
            return WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT;
        }

        if ($whereOldResolved) {
            return WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL;
        }
        if ($lookupOldResolved) {
            return WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL;
        }
        if ($currentKeyMode !== CurrentKeyMode::UNAVAILABLE) {
            return WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED;
        }

        return WriteGraphEmissionPath::FAIL;
    }

    private function validateWriteGraphEmissionPath(
        WriteGraphEmissionPath $path,
        CurrentKeyMode $currentKeyMode,
        string $relationId,
        CrudSide $side,
        string $mutationKind,
    ): void {
        if ($path === WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED
            && $currentKeyMode === CurrentKeyMode::UNAVAILABLE
        ) {
            $this->failWriteGraphMutation($relationId, "{$side->value} snapshot miss fallback");
        }

        if ($path === WriteGraphEmissionPath::FAIL) {
            $this->failWriteGraphMutation(
                $relationId,
                "{$side->value} write-graph {$mutationKind} without deterministic old-key source",
            );
        }
    }

    /**
     * @return never
     */
    private function failWriteGraphMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }

    /**
     * Write-graph key stability with fail-fast parity.
     *
     * Matches the renderer's renderOwnerCollectionCurrentKeyStableExpr /
     * renderTargetCollectionCurrentKeyStableExpr exactly: any unguardable
     * UPDATE statement immediately returns [true, null] (UNAVAILABLE).
     * This differs from the generic resolveKeyStability() which accumulates
     * mutatesKey and guardFields independently.
     *
     * @return array{0: bool, 1: string[]|null} [mutatesKey, guardFields]
     */
    private function resolveWriteGraphKeyStability(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        array $properties,
        ?string $fieldsVar,
    ): array {
        $updateIds = $resultMap->getUpdateIds();
        if ($updateIds === []) {
            return [true, null]; // No update statements → UNAVAILABLE (matches renderer null)
        }

        $guardFields = null;

        foreach ($updateIds as $updateId) {
            $statement = $mapper->getStatement($updateId);
            if ($statement === null || $statement->getKind() !== StatementIr::KIND_UPDATE) {
                continue;
            }

            if (!$statement->isDynamic()) {
                if ($this->statementMutatesCollectionKey($mapper, $statement, $resultMap, $paramColumns, $properties)) {
                    return [true, null]; // Fail-fast: static mutation → UNAVAILABLE
                }
                continue;
            }

            // Dynamic statement — must have 'fields' param to be guardable
            if ($fieldsVar === null || !in_array('fields', $this->context->orderedParams($statement), true)) {
                return [true, null]; // Fail-fast: unguardable dynamic → UNAVAILABLE
            }

            $names = $this->computeGuardFieldNames($paramOrder, $paramColumns, $properties);
            if ($names === []) {
                return [true, null]; // Fail-fast: no guard field names → UNAVAILABLE
            }

            // Guard fields are per-relation (paramOrder/paramColumns/properties are fixed
            // for a given relation), so all guardable statements produce the same names.
            $guardFields = $names;
        }

        if ($guardFields === null) {
            return [false, null]; // All statements non-mutating → STABLE
        }

        return [false, $guardFields]; // Guardable → GUARDED
    }

    // -------------------------------------------------------------------------
    // CRUD emission planning
    // -------------------------------------------------------------------------

    /**
     * Plan the exact emission path for a single CRUD relation eviction.
     *
     * The renderer resolves sources (current key, snapshot, WHERE, lookup) and
     * reports availability as booleans. This method computes key stability,
     * guard fields, and the exact emission path — the renderer only emits.
     *
     * @param array{
     *   relationId: string,
     *   paramOrder?: string[],
     *   paramColumns?: array<string, string>,
     *   ownerProperties?: array<string, string>,
     *   targetProperties?: array<string, string>,
     *   ownerLookup?: array,
     *   targetLookup?: array,
     * } $config
     */
    public function planCrudEmission(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
        CrudResolutionAvailability $availability,
        CrudSide $side,
    ): CrudEmissionPlan {
        $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
        $properties = $config['ownerProperties'] ?? $config['targetProperties'] ?? null;
        $propertiesArray = is_array($properties) ? $properties : [];

        [$mutatesKey, $guardFields] = $this->resolveCrudKeyStability(
            $mapper, $statement, $resultMap,
            $paramOrder, $paramColumns, $propertiesArray, $side,
        );

        $currentKeyMode = match (true) {
            !$mutatesKey && $guardFields === null => CurrentKeyMode::STABLE,
            $guardFields !== null => CurrentKeyMode::GUARDED,
            default => CurrentKeyMode::UNAVAILABLE,
        };

        $path = $this->resolveCrudEmissionPath(
            $availability, $statement->getKind(), $side, $currentKeyMode,
        );

        $this->validateCrudEmissionPath(
            $path, $availability, $currentKeyMode,
            $config['relationId'], $side, $statement->getKind(),
        );

        return new CrudEmissionPlan($path, $currentKeyMode, $guardFields);
    }

    /**
     * @return array{0: bool, 1: string[]|null} [mutatesKey, guardFields]
     */
    private function resolveCrudKeyStability(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        array $properties,
        CrudSide $side,
    ): array {
        if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
            return [false, null];
        }

        if (!$statement->isDynamic()) {
            $mutates = $this->statementMutatesCollectionKey(
                $mapper, $statement, $resultMap, $paramColumns, $properties,
            );
            return [$mutates, null];
        }

        // Dynamic statement — for CRUD the 'fields' param is always available in scope
        if (!in_array('fields', $this->context->orderedParams($statement), true)) {
            return [true, null];
        }

        $guardFields = $side === CrudSide::TARGET
            ? $this->computeTargetGuardFieldNames($mapper, $statement, $resultMap, $paramOrder, $paramColumns, $properties)
            : $this->computeGuardFieldNames($paramOrder, $paramColumns, $properties);

        if ($guardFields === []) {
            return [true, null];
        }

        return [false, $guardFields];
    }

    /**
     * Target-specific guard field names including write-map property names.
     *
     * @return string[]
     */
    private function computeTargetGuardFieldNames(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
    ): array {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapColumns = [];
        if ($writeMap !== null && ltrim($writeMap->getType(), '\\') === ltrim($resultMap->getType(), '\\')) {
            $writeMapColumns = $this->writeMapColumnPlan($mapper, $writeMap);
        }

        $names = [];
        foreach ($paramOrder as $paramName) {
            $names[$paramName] = true;

            $column = $paramColumns[$paramName] ?? null;
            if (is_string($column) && $column !== '') {
                $names[$column] = true;
                $writeProperty = $writeMapColumns[$column]['property'] ?? null;
                if (is_string($writeProperty) && $writeProperty !== '') {
                    $names[$writeProperty] = true;
                }
            }

            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            if (is_string($property) && $property !== '') {
                $names[$property] = true;
            }
        }

        return array_keys($names);
    }

    private function resolveCrudEmissionPath(
        CrudResolutionAvailability $a,
        string $mutationKind,
        CrudSide $side,
        CurrentKeyMode $currentKeyMode,
    ): CrudEmissionPath {
        if ($mutationKind === StatementIr::KIND_INSERT) {
            return $a->currentResolved
                ? CrudEmissionPath::INSERT_CURRENT
                : CrudEmissionPath::FAIL;
        }

        if ($mutationKind === StatementIr::KIND_UPDATE) {
            if ($a->currentResolved && $a->snapshotResolved && $a->snapshotOldResolved) {
                if ($a->whereOldResolved) {
                    return CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE;
                }
                if ($a->lookupOldResolved) {
                    return CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP;
                }
                return CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED;
            }
            if ($a->currentResolved && $a->whereOldResolved) {
                return CrudEmissionPath::UPDATE_WHERE_DUAL;
            }
            if ($a->currentResolved && $a->lookupOldResolved) {
                return CrudEmissionPath::UPDATE_LOOKUP_DUAL;
            }
            if ($a->currentResolved && $currentKeyMode !== CurrentKeyMode::UNAVAILABLE) {
                return CrudEmissionPath::UPDATE_GUARDED_CURRENT;
            }
            return CrudEmissionPath::FAIL;
        }

        if ($mutationKind === StatementIr::KIND_DELETE) {
            if ($a->currentResolved && $a->snapshotResolved && $a->snapshotOldResolved) {
                if ($a->whereOldResolved) {
                    return CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE;
                }
                if ($a->lookupOldResolved) {
                    return CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP;
                }
                return CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT;
            }
            if ($a->currentResolved && $a->whereOldResolved) {
                return CrudEmissionPath::DELETE_WHERE_DUAL;
            }
            if ($a->currentResolved && $a->lookupOldResolved) {
                return CrudEmissionPath::DELETE_LOOKUP_DUAL;
            }
            if ($a->currentResolved) {
                return CrudEmissionPath::DELETE_CURRENT_ONLY;
            }
            if ($side === CrudSide::OWNER) {
                if ($a->whereOldResolved) {
                    return CrudEmissionPath::DELETE_WHERE_ONLY;
                }
                if ($a->lookupOldResolved) {
                    return CrudEmissionPath::DELETE_LOOKUP_ONLY;
                }
            } else {
                if ($a->lookupOldResolved) {
                    return CrudEmissionPath::DELETE_LOOKUP_ONLY;
                }
                if ($a->whereOldResolved) {
                    return CrudEmissionPath::DELETE_WHERE_ONLY;
                }
            }
            return CrudEmissionPath::FAIL;
        }

        return CrudEmissionPath::FAIL;
    }

    private function validateCrudEmissionPath(
        CrudEmissionPath $path,
        CrudResolutionAvailability $availability,
        CurrentKeyMode $currentKeyMode,
        string $relationId,
        CrudSide $side,
        string $mutationKind,
    ): void {
        $sideLabel = $side->value;

        if ($path === CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED
            && $currentKeyMode === CurrentKeyMode::UNAVAILABLE
        ) {
            $this->failCrudMutation($relationId, "{$sideLabel} snapshot miss fallback");
        }

        if ($path !== CrudEmissionPath::FAIL) {
            return;
        }

        if ($mutationKind === StatementIr::KIND_INSERT) {
            $this->failCrudMutation($relationId, "{$sideLabel} insert key recovery");
        }

        if ($mutationKind === StatementIr::KIND_UPDATE) {
            $this->failCrudMutation($relationId, "{$sideLabel} update without deterministic current key");
        }

        if ($mutationKind === StatementIr::KIND_DELETE) {
            if ($availability->snapshotResolved && $availability->snapshotOldResolved) {
                $context = $sideLabel === 'owner'
                    ? 'owner delete snapshot miss without deterministic current key'
                    : 'target delete snapshot miss without deterministic fallback key';
                $this->failCrudMutation($relationId, $context);
            }
        }

        $this->failCrudMutation($relationId, "{$sideLabel} CRUD fallback");
    }

    /**
     * @return never
     */
    private function failCrudMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic invalidation metadata for {$context}."
        );
    }

    // -------------------------------------------------------------------------
    // Core decision logic
    // -------------------------------------------------------------------------

    /**
     * @param StatementIr[] $updateStatements
     */
    private function buildEvictionPlan(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $config,
        array $updateStatements,
        ?string $fieldsVar,
        string $mutationKind,
        bool $snapshotAvailable = false,
    ): CollectionCacheEvictionPlan {
        $relationId = $config['relationId'];
        $region = $config['region'];
        $paramOrder = is_array($config['paramOrder'] ?? null) ? $config['paramOrder'] : [];
        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
        $properties = $config['ownerProperties'] ?? $config['targetProperties'] ?? null;
        $lookup = is_array($config['ownerLookup'] ?? $config['targetLookup'] ?? null)
            ? ($config['ownerLookup'] ?? $config['targetLookup'])
            : null;

        $keyColumns = array_values($paramColumns);
        $keyProperties = is_array($properties) ? $properties : [];

        // Determine key stability across all update statements
        [$mutatesKey, $guardFields] = $this->resolveKeyStability(
            $mapper, $resultMap, $updateStatements,
            $paramOrder, $paramColumns, $keyProperties,
            $fieldsVar,
        );

        // Determine old-key recovery sources
        $whereTokens = null;
        $lookupPlan = null;

        if ($mutatesKey && $mutationKind === StatementIr::KIND_UPDATE) {
            // Try WHERE-based recovery from the first update statement
            foreach ($updateStatements as $stmt) {
                foreach ($paramOrder as $paramName) {
                    $column = $paramColumns[$paramName] ?? null;
                    $property = $keyProperties[$paramName] ?? null;
                    $tokens = $this->findWhereParamTokens($mapper, $stmt, $resultMap, $column ?? $paramName, $property);
                    if ($tokens !== []) {
                        $whereTokens = $tokens;
                        break 2;
                    }
                }
            }

            // Try lookup-based recovery
            if ($lookup !== null) {
                $lookupPlan = new OldKeyLookupPlan(
                    $lookup['statementId'],
                    $lookup['paramOrder'] ?? [],
                    $lookup['paramColumns'] ?? [],
                );
            }
        }

        // Determine strategy
        $strategy = $this->resolveStrategy(
            $mutatesKey, $guardFields, $whereTokens, $lookupPlan,
            $snapshotAvailable, $mutationKind,
        );

        return new CollectionCacheEvictionPlan(
            relationId: $relationId,
            region: $region,
            keyColumns: $keyColumns,
            keyProperties: $keyProperties,
            strategy: $strategy,
            dynamicGuardFields: $guardFields,
            whereOldKeyTokens: $whereTokens,
            lookupPlan: $lookupPlan,
            snapshotAvailable: $snapshotAvailable,
        );
    }

    private function resolveStrategy(
        bool $mutatesKey,
        ?array $guardFields,
        ?array $whereTokens,
        ?OldKeyLookupPlan $lookupPlan,
        bool $snapshotAvailable,
        string $mutationKind,
    ): EvictionStrategy {
        if (!$mutatesKey && $guardFields === null) {
            return EvictionStrategy::CURRENT_ONLY;
        }

        if ($guardFields !== null) {
            return EvictionStrategy::GUARDED_FALLBACK;
        }

        // Key mutates — need old key
        if ($snapshotAvailable || $whereTokens !== null || $lookupPlan !== null) {
            return EvictionStrategy::DUAL_KEY;
        }

        if ($mutationKind === StatementIr::KIND_INSERT || $mutationKind === StatementIr::KIND_DELETE) {
            return EvictionStrategy::CURRENT_ONLY;
        }

        return EvictionStrategy::FAIL;
    }

    /**
     * @param StatementIr[] $statements
     * @return array{0: bool, 1: string[]|null} [mutatesKey, guardFields]
     */
    private function resolveKeyStability(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        array $statements,
        array $paramOrder,
        array $paramColumns,
        array $properties,
        ?string $fieldsVar,
    ): array {
        $mutatesKey = false;
        $guardFields = null;

        foreach ($statements as $statement) {
            if ($statement->getKind() !== StatementIr::KIND_UPDATE) {
                continue;
            }

            if (!$statement->isDynamic()) {
                if ($this->statementMutatesCollectionKey($mapper, $statement, $resultMap, $paramColumns, $properties)) {
                    $mutatesKey = true;
                }
                continue;
            }

            // Dynamic statement
            if ($fieldsVar === null || !in_array('fields', $this->context->orderedParams($statement), true)) {
                $mutatesKey = true;
                continue;
            }

            // Can guard — compute guard field names
            $names = $this->computeGuardFieldNames($paramOrder, $paramColumns, $properties);
            if ($names === []) {
                $mutatesKey = true;
                continue;
            }

            $guardFields = $guardFields === null ? $names : array_values(array_unique([...$guardFields, ...$names]));
        }

        return [$mutatesKey, $guardFields];
    }

    /**
     * @return string[]
     */
    private function computeGuardFieldNames(array $paramOrder, array $paramColumns, array $properties): array
    {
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
        return array_keys($names);
    }

    // -------------------------------------------------------------------------
    // Decision helpers (moved from renderers)
    // -------------------------------------------------------------------------

    private function statementMutatesCollectionKey(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramColumns,
        ?array $properties = null,
    ): bool {
        return CollectionKeyMutationDetector::statementMutates(
            $statement,
            $paramColumns,
            $properties,
            $this->writeMapColumnsForResultMap($mapper, $statement, $resultMap),
        );
    }

    /**
     * @return string[]
     */
    private function findWhereParamTokens(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        string $column,
        ?string $property = null,
    ): array {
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
        ?string $property = null,
    ): array {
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
            if ($writeMap !== null && ltrim($writeMap->getType(), '\\') === ltrim($resultMap->getType(), '\\')) {
                foreach (WriteMapPropertyMatcher::columnsForProperty($this->writeMapColumnPlan($mapper, $writeMap), $property) as $candidate) {
                    if ($candidate !== '') {
                        $candidates[$candidate] = true;
                    }
                }
            }
        }

        return array_keys($candidates);
    }

    /**
     * @return array<string, mixed>
     */
    private function writeMapColumnsForResultMap(MapperIr $mapper, StatementIr $statement, ResultMapIr $resultMap): array
    {
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        if ($writeMap === null || ltrim($writeMap->getType(), '\\') !== ltrim($resultMap->getType(), '\\')) {
            return [];
        }
        return $this->writeMapColumnPlan($mapper, $writeMap);
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }
        return $mapper->getWriteMap($writeMapId);
    }

    private function writeMapColumnPlan(MapperIr $mapper, ?WriteMapIr $writeMap): array
    {
        if ($writeMap === null) {
            return [];
        }

        $map = [];
        foreach ($writeMap->getFields() as $field) {
            $map[$field->getColumn()] = [
                'property' => $field->getProperty(),
                'write' => $field->getWrite(),
            ];
        }
        foreach ($writeMap->getEmbeddables() as $embeddable) {
            $embeddableMap = $mapper->getEmbeddableMap($embeddable->getMapId());
            if ($embeddableMap === null) {
                continue;
            }
            $prefix = $embeddable->getColumnPrefix() ?? '';
            foreach ($embeddableMap->getFields() as $field) {
                $map[$prefix . $field->getColumn()] = [
                    'property' => $embeddable->getProperty() . '.' . $field->getProperty(),
                    'write' => $embeddable->getWrite(),
                ];
            }
        }
        return $map;
    }

    /**
     * @return StatementIr[]
     */
    private function resolveUpdateStatements(MapperIr $mapper, ResultMapIr $resultMap): array
    {
        $statements = [];
        foreach ($resultMap->getUpdateIds() as $updateId) {
            $stmt = $mapper->getStatement($updateId);
            if ($stmt !== null && $stmt->getKind() === StatementIr::KIND_UPDATE) {
                $statements[] = $stmt;
            }
        }
        return $statements;
    }
}
