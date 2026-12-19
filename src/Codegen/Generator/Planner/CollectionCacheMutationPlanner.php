<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

use Archetype\Codegen\Generator\CollectionKeyColumnCandidates;
use Archetype\Codegen\Generator\CollectionKeyMutationDetector;
use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\ResultMapTokenPropertyResolver;
use Archetype\Codegen\Generator\StatementPatternSql;
use Archetype\Codegen\Generator\WriteMapPropertyMatcher;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\MethodSignatureIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Ir\WriteMapIr;

/**
 * @phpstan-import-type RelationConfig from CollectionCachePlan
 * @phpstan-type KeyConfig array{
 *     relationId:string, paramOrder:string[], paramColumns:array<string,string>,
 *     ownerProperties?:?array<string,string>, targetProperties?:?array<string,string>
 * }
 * @phpstan-type BatchConfig array{
 *     relationId:string, paramColumns?:array<string,string>, targetProperties?:?array<string,string>
 * }
 */
final class CollectionCacheMutationPlanner
{
    public function __construct(private readonly GeneratorContext $context) {}

    /**
     * @param KeyConfig $config
     * @return array<string, string>|null
     */
    private function keyProperties(array $config, CrudSide $side): ?array
    {
        return $side === CrudSide::OWNER
            ? ($config['ownerProperties'] ?? null)
            : ($config['targetProperties'] ?? null);
    }

    /**
     * Plan once per map and operation. Full and partial updates share the same old-key source.
     *
     * @return list<WriteGraphEvictionPlan>
     */
    public function planWriteGraphEmission(
        MapperIr $mapper,
        ResultMapIr $map,
        CollectionCachePlan $cache,
        string $mutationKind,
    ): array {
        if (!$cache->affectsType($map->getType())) {
            return [];
        }

        $type = ltrim($map->getType(), '\\');
        $snapshot = $mutationKind === StatementIr::KIND_UPDATE;
        if ($snapshot && $map->getUpdateIds() === []) {
            // Relation statements and child writes schedule their own evictions.
            return [];
        }
        $assigned = $mutationKind === StatementIr::KIND_INSERT ? $this->assignedInsertProperties($mapper, $map) : null;
        if ($assigned === []) {
            return [];
        }
        $plans = [];
        foreach (CrudSide::cases() as $side) {
            $ids = $side === CrudSide::OWNER
                ? ($cache->ownerIdsByType[$type] ?? [])
                : ($cache->targetIdsByType[$type] ?? []);
            if ($ids !== [] && $snapshot && $map->getIdProperties() === []) {
                throw new \RuntimeException(
                    "Cached collection {$side->value} type '{$type}' requires deterministic write-graph key eviction context."
                );
            }

            foreach ($ids as $id) {
                $config = $cache->relations[$id];
                if ($assigned !== null && array_intersect($assigned, $this->keyProperties($config, $side) ?? []) === []) {
                    continue;
                }
                $plans[] = $this->planGraphRelation($mapper, $map, $config, $side, $mutationKind, $snapshot);
            }
        }
        return $plans;
    }

    /**
     * Insert statements already evict keys bound before SQL. Only keys assigned by
     * the insert need a second read from the entity, once the database has replied.
     *
     * @return string[]|null Properties assigned by the insert, or null for a returned row.
     */
    private function assignedInsertProperties(MapperIr $mapper, ResultMapIr $map): ?array
    {
        $assigned = $map->getIdStrategy() === ResultMapIr::ID_STRATEGY_GENERATED ? $map->getIdProperties() : [];
        foreach ($map->getInsertIds() as $id) {
            $statement = $mapper->getStatement($id) ?? throw new \LogicException("Unknown insert '{$id}'");
            if ($statement->getAssignToParam() !== null) {
                return null;
            }
            $property = $statement->getSelectKey()?->getKeyProperty();
            if ($property !== null) {
                $assigned[] = $property;
            }
        }
        return $assigned;
    }

    /** @param RelationConfig $config */
    private function planGraphRelation(
        MapperIr $mapper,
        ResultMapIr $map,
        array $config,
        CrudSide $side,
        string $mutationKind,
        bool $snapshot,
    ): WriteGraphEvictionPlan {
        $id = $config['relationId'];
        $order = $config['paramOrder'];
        $columns = $config['paramColumns'];
        $properties = $this->keyProperties($config, $side);
        if ($order === [] || $properties === null || count($columns) !== count($order)) {
            $this->failWriteGraphMutation($id, "write-graph {$side->value} relation config");
        }

        $key = [];
        foreach ($order as $name) {
            $property = $properties[$name] ?? '';
            $column = $columns[$name] ?? '';
            if ($property === '' || $column === '') {
                $this->failWriteGraphMutation($id, "write-graph {$side->value} key materialization");
            }
            $key[$name] = ['property' => $property, 'column' => $column];
        }

        if ($snapshot) {
            $where = $this->writeGraphWhereProperties($mapper, $map, $key);
            if ($where !== null) {
                return new WriteGraphEvictionPlan(
                    $id, $side, WriteGraphEmissionPath::SNAPSHOT_MISS_WHERE_DUAL, $key, whereProperties: $where,
                );
            }
        }

        if ($snapshot || ($side === CrudSide::TARGET && $mutationKind === StatementIr::KIND_DELETE)) {
            $lookup = $this->planLookupOldRecovery(
                $mapper, null, $map, $order, $columns, $properties,
                $side === CrudSide::OWNER ? $config['ownerLookup'] : $config['targetLookup'],
            );
            if ($lookup !== null) {
                $path = $snapshot
                    ? WriteGraphEmissionPath::SNAPSHOT_MISS_LOOKUP_DUAL
                    : WriteGraphEmissionPath::NO_SNAPSHOT_DELETE_LOOKUP_DUAL;
                return new WriteGraphEvictionPlan($id, $side, $path, $key, lookup: $lookup);
            }
        }

        if (!$snapshot) {
            return new WriteGraphEvictionPlan($id, $side, WriteGraphEmissionPath::NO_SNAPSHOT_EVICT_CURRENT, $key);
        }

        $guard = $this->writeGraphGuardFields($mapper, $map, $order, $columns, $properties);
        if ($guard === null) {
            $this->failWriteGraphMutation($id, "{$side->value} write-graph {$mutationKind} without deterministic old-key source");
        }

        return new WriteGraphEvictionPlan(
            $id, $side, WriteGraphEmissionPath::SNAPSHOT_MISS_GUARDED, $key, guardFields: $guard,
        );
    }

    /** @param BatchConfig $config */
    public function planBatchEmission(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
        bool $currentResolved,
        bool $lookupResolved,
        string $mutationType,
    ): BatchEmissionPlan {
        $relationId = $config['relationId'];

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

    /** @param BatchConfig $config */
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
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $properties,
    ): ?CrudCurrentKeyPlan {
        $signature = $statement->getMethodSignature();
        $statementParams = $statement->getParamOrder();
        $entityType = ltrim($resultMap->getType(), '\\');
        $objectParam = $signature?->firstParameterOfClass($entityType);

        $paramSources = [];
        foreach ($paramOrder as $paramName) {
            $property = $properties[$paramName] ?? null;
            if (!is_string($property) || $property === '') {
                return null;
            }

            $source = $this->resolveOwnerCurrentKeySource(
                $statementParams, $signature, $entityType, $objectParam,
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
        $signature = $statement->getMethodSignature();
        $statementParams = $statement->getParamOrder();
        $entityType = ltrim($resultMap->getType(), '\\');
        $objectParam = $signature?->firstParameterOfClass($entityType);
        $writeMap = $this->resolveWriteMap($mapper, $statement);
        $writeMapMatches = $writeMap !== null
            && ltrim($writeMap->getType(), '\\') === $entityType;
        $writeMapColumns = $writeMapMatches ? WriteMapColumnPlanner::properties($mapper, $writeMap) : [];

        $paramSources = [];
        foreach ($paramOrder as $paramName) {
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }

            $source = $this->resolveTargetCurrentKeySource(
                $statementParams, $signature, $entityType, $objectParam,
                $paramName, is_string($property) && $property !== '' ? $property : null,
                $column, $writeMapColumns,
            );
            if ($source === null) {
                return null;
            }
            $paramSources[] = ['paramName' => $paramName] + $source;
        }

        return new CrudCurrentKeyPlan($paramSources);
    }

    /**
     * @param string[] $statementParams
     * @return array{sourceKind: CrudCurrentKeySourceKind, sourceParam: string, property: ?string}|null
     */
    private function resolveOwnerCurrentKeySource(
        array $statementParams,
        ?MethodSignatureIr $signature,
        string $entityType,
        ?string $objectParam,
        string $paramName,
        string $property,
    ): ?array {
        // 1-2: paramName in statement params
        if (in_array($paramName, $statementParams, true)) {
            $typeName = $signature?->parameterClass($paramName);
            if ($typeName === null) {
                return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $paramName, 'property' => null];
            }
            if ($typeName === $entityType) {
                return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $paramName, 'property' => $property];
            }
        }

        // 3-4: property as param name (no dot)
        if (!str_contains($property, '.') && in_array($property, $statementParams, true)) {
            $typeName = $signature?->parameterClass($property);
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
     * @param string[] $statementParams
     * @param array<string,string> $writeMapColumns
     * @return array{sourceKind: CrudCurrentKeySourceKind, sourceParam: string, property: ?string}|null
     */
    private function resolveTargetCurrentKeySource(
        array $statementParams,
        ?MethodSignatureIr $signature,
        string $entityType,
        ?string $objectParam,
        string $paramName,
        ?string $property,
        string $column,
        array $writeMapColumns,
    ): ?array {
        // 1: paramName untyped (works regardless of property)
        if (in_array($paramName, $statementParams, true) && $signature?->parameterClass($paramName) === null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $paramName, 'property' => null];
        }

        // 2-5: property-based tier (only when property is set)
        if ($property !== null) {
            if (in_array($paramName, $statementParams, true) && $signature?->parameterClass($paramName) === $entityType) {
                return ['sourceKind' => CrudCurrentKeySourceKind::RESULT_MAP_OBJECT_READ, 'sourceParam' => $paramName, 'property' => $property];
            }
            if (!str_contains($property, '.') && in_array($property, $statementParams, true)) {
                $typeName = $signature?->parameterClass($property);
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
        if (in_array($column, $statementParams, true) && $signature?->parameterClass($column) === null) {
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

        if (!str_contains($writeProperty, '.') && in_array($writeProperty, $statementParams, true) && $signature?->parameterClass($writeProperty) === null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::SCALAR_PARAM, 'sourceParam' => $writeProperty, 'property' => null];
        }

        if ($objectParam !== null) {
            return ['sourceKind' => CrudCurrentKeySourceKind::WRITE_MAP_OBJECT_READ, 'sourceParam' => $objectParam, 'property' => $writeProperty];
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
     * A graph write has no single statement. Collect its candidate columns from all its write maps.
     *
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     * @param array{statementId?: string, paramOrder?: string[], paramColumns?: array<string, string>}|null $lookupConfig
     */
    public function planLookupOldRecovery(
        MapperIr $mapper,
        ?StatementIr $statement,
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

        $idColumns = $resultMap->getIdColumns();
        $idProperties = $resultMap->getIdProperties();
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
            if ($entityProperty === null) {
                return null;
            }

            $lookupArgs[] = ['paramName' => $lookupParamName, 'property' => $entityProperty];
        }

        $writeMapColumns = $statement === null
            ? $this->resolveWriteGraphWriteMapColumns($mapper, $resultMap)
            : $this->writeMapColumnsForResultMap($mapper, $statement, $resultMap);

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
     * Each component must identify one previous property across the entire update chain.
     * Resolve aliases before comparing candidates, independently of PHP temporary names.
     *
     * @param array<string, array{property:string, column:string}> $key
     * @return array<string, string>|null
     */
    private function writeGraphWhereProperties(MapperIr $mapper, ResultMapIr $map, array $key): ?array
    {
        $previous = [];
        foreach ($key as $name => ['column' => $column, 'property' => $property]) {
            foreach ($map->getUpdateIds() as $updateId) {
                $statement = $mapper->getStatement($updateId);
                if ($statement === null || $statement->getKind() !== StatementIr::KIND_UPDATE) {
                    continue;
                }
                $entity = $statement->getMethodSignature()?->firstParameterOfClass($map->getType());
                if ($entity === null) {
                    continue;
                }
                foreach ($this->findWhereParamTokens($mapper, $statement, $map, $column, $property) as $token) {
                    $candidate = $this->graphWhereProperty($mapper, $statement, $map, $entity, $token);
                    if ($candidate === null || $candidate === $property) {
                        continue;
                    }
                    if (isset($previous[$name]) && $previous[$name] !== $candidate) {
                        return null;
                    }
                    $previous[$name] = $candidate;
                }
            }
            if (!isset($previous[$name])) {
                return null;
            }
        }
        return $previous;
    }

    private function graphWhereProperty(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $map,
        string $entity,
        string $token,
    ): ?string {
        $root = $this->context->rootParamName($token);
        if ($root === $token) {
            if ($map->findField($token) !== null) {
                return $token;
            }
            return WriteMapPropertyMatcher::propertyForToken(
                $this->writeMapColumnsForResultMap($mapper, $statement, $map), $token,
            );
        }
        if ($root !== $entity) {
            return null;
        }
        return ResultMapTokenPropertyResolver::normalizeOrOriginal(
            $map,
            WriteMapColumnPlanner::properties($mapper, $this->resolveWriteMap($mapper, $statement)),
            substr($token, strlen($root) + 1),
        );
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

    private function failWriteGraphMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        );
    }

    /**
     * @param string[] $order
     * @param array<string,string> $columns
     * @param array<string,string> $properties
     * @return string[]|null Empty for a stable key, null if an update can change the key without a field mask.
     */
    private function writeGraphGuardFields(
        MapperIr $mapper,
        ResultMapIr $map,
        array $order,
        array $columns,
        array $properties,
    ): ?array {
        $dynamic = false;
        foreach ($map->getUpdateIds() as $id) {
            $statement = $mapper->getStatement($id);
            if ($statement === null || $statement->getKind() !== StatementIr::KIND_UPDATE) {
                continue;
            }
            if ($statement->isDynamic()) {
                if (!in_array('fields', $statement->getParamOrder(), true)) {
                    return null;
                }
                $dynamic = true;
            } elseif ($this->statementMutatesCollectionKey($mapper, $statement, $map, $columns, $properties)) {
                return null;
            }
        }
        return $dynamic ? $this->computeGuardFieldNames($order, $columns, $properties) : [];
    }

    // -------------------------------------------------------------------------
    // CRUD emission planning
    // -------------------------------------------------------------------------

    /** @param KeyConfig $config */
    public function planCrudEmission(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
        CrudResolutionAvailability $availability,
        CrudSide $side,
    ): CrudEmissionPlan {
        $paramOrder = $config['paramOrder'];
        $paramColumns = $config['paramColumns'];
        $properties = $this->keyProperties($config, $side) ?? [];

        [$mutatesKey, $guardFields] = $this->resolveCrudKeyStability(
            $mapper, $statement, $resultMap,
            $paramOrder, $paramColumns, $properties, $side,
        );

        $currentKeyMode = match (true) {
            !$mutatesKey && $guardFields === null => CurrentKeyMode::STABLE,
            $guardFields !== null => CurrentKeyMode::GUARDED,
            default => CurrentKeyMode::UNAVAILABLE,
        };

        $path = $this->resolveCrudEmissionPath(
            $availability, $statement->getKind(), $side, $currentKeyMode, $config['relationId'],
        );

        return new CrudEmissionPlan($path, $currentKeyMode, $guardFields);
    }

    /**
     * @param string[] $paramOrder
     * @param array<string,string> $paramColumns
     * @param array<string,string> $properties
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
        if (!in_array('fields', $statement->getParamOrder(), true)) {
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
     * @param string[] $paramOrder
     * @param array<string,string> $paramColumns
     * @param ?array<string,string> $properties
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
            $writeMapColumns = WriteMapColumnPlanner::plan($mapper, $writeMap);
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
        CrudResolutionAvailability $keys,
        string $mutationKind,
        CrudSide $side,
        CurrentKeyMode $currentKeyMode,
        string $relationId,
    ): CrudEmissionPath {
        $snapshot = $keys->snapshotResolved && $keys->snapshotOldResolved;
        if ($mutationKind === StatementIr::KIND_INSERT) {
            if (!$keys->currentResolved) {
                $this->failCrudMutation($relationId, "{$side->value} insert key recovery");
            }
            return CrudEmissionPath::INSERT_CURRENT;
        }

        if ($mutationKind === StatementIr::KIND_UPDATE) {
            if (!$keys->currentResolved) {
                $this->failCrudMutation($relationId, "{$side->value} update without deterministic current key");
            }
            if ($keys->whereOldResolved) {
                return $snapshot ? CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_WHERE : CrudEmissionPath::UPDATE_WHERE_DUAL;
            }
            if ($keys->lookupOldResolved) {
                return $snapshot ? CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_LOOKUP : CrudEmissionPath::UPDATE_LOOKUP_DUAL;
            }
            if ($currentKeyMode === CurrentKeyMode::UNAVAILABLE) {
                $reason = $snapshot ? 'snapshot miss fallback' : 'update without deterministic current key';
                $this->failCrudMutation($relationId, "{$side->value} {$reason}");
            }
            return $snapshot ? CrudEmissionPath::UPDATE_SNAPSHOT_DUAL_FALLBACK_GUARDED : CrudEmissionPath::UPDATE_GUARDED_CURRENT;
        }

        if ($mutationKind === StatementIr::KIND_DELETE) {
            if ($keys->currentResolved) {
                if ($keys->whereOldResolved) {
                    return $snapshot ? CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_WHERE : CrudEmissionPath::DELETE_WHERE_DUAL;
                }
                if ($keys->lookupOldResolved) {
                    return $snapshot ? CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_LOOKUP : CrudEmissionPath::DELETE_LOOKUP_DUAL;
                }
                return $snapshot ? CrudEmissionPath::DELETE_SNAPSHOT_DUAL_FALLBACK_CURRENT : CrudEmissionPath::DELETE_CURRENT_ONLY;
            }

            // Without a current key the target lookup takes precedence over the WHERE clause.
            if ($keys->whereOldResolved && ($side === CrudSide::OWNER || !$keys->lookupOldResolved)) {
                return CrudEmissionPath::DELETE_WHERE_ONLY;
            }
            if ($keys->lookupOldResolved) {
                return CrudEmissionPath::DELETE_LOOKUP_ONLY;
            }
            if ($snapshot) {
                $context = $side === CrudSide::OWNER
                    ? 'owner delete snapshot miss without deterministic current key'
                    : 'target delete snapshot miss without deterministic fallback key';
                $this->failCrudMutation($relationId, $context);
            }
        }

        $this->failCrudMutation($relationId, "{$side->value} CRUD fallback");
    }

    private function failCrudMutation(string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic invalidation metadata for {$context}."
        );
    }

    /**
     * @param string[] $paramOrder
     * @param array<string,string> $paramColumns
     * @param array<string,string> $properties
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

    /**
     * @param array<string,string> $paramColumns
     * @param ?array<string,string> $properties
     */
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
                foreach (WriteMapPropertyMatcher::columnsForProperty(WriteMapColumnPlanner::plan($mapper, $writeMap), $property) as $candidate) {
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
        return WriteMapColumnPlanner::plan($mapper, $writeMap);
    }

    private function resolveWriteMap(MapperIr $mapper, StatementIr $statement): ?WriteMapIr
    {
        $writeMapId = $statement->getWriteMapId();
        if ($writeMapId === null) {
            return null;
        }
        return $mapper->getWriteMap($writeMapId);
    }
}
