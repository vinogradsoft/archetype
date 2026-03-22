<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator\Planner;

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
     * Plan evictions for owner-side write-graph (all updateIds, fieldsVar, mutationKind).
     *
     * @return array<string, CollectionCacheEvictionPlan> keyed by relationId
     */
    public function planWriteGraphOwnerEvictions(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $mutationKind,
        ?string $fieldsVar,
        bool $snapshotAvailable,
    ): array {
        $ownerType = ltrim($resultMap->getType(), '\\');
        $relationIds = $this->cachePlanner->buildOwnerRelationIdsByType($mapper)[$ownerType] ?? [];
        if ($relationIds === []) {
            return [];
        }

        $allConfigs = $this->cachePlanner->buildRelationConfigs($mapper);
        $statements = $this->resolveUpdateStatements($mapper, $resultMap);
        $plans = [];

        foreach ($relationIds as $relationId) {
            $config = $allConfigs[$relationId] ?? null;
            if ($config === null) {
                continue;
            }
            $plans[$relationId] = $this->buildEvictionPlan(
                $mapper, $resultMap, $config,
                $statements, $fieldsVar, $mutationKind, $snapshotAvailable,
            );
        }
        return $plans;
    }

    /**
     * Plan evictions for target-side write-graph.
     *
     * @return array<string, CollectionCacheEvictionPlan> keyed by relationId
     */
    public function planWriteGraphTargetEvictions(
        MapperIr $mapper,
        ResultMapIr $resultMap,
        string $mutationKind,
        ?string $fieldsVar,
        bool $snapshotAvailable,
    ): array {
        $targetType = ltrim($resultMap->getType(), '\\');
        $relationIds = $this->cachePlanner->buildTargetRelationIdsByType($mapper)[$targetType] ?? [];
        if ($relationIds === []) {
            return [];
        }

        $allConfigs = $this->cachePlanner->buildRelationConfigs($mapper);
        $statements = $this->resolveUpdateStatements($mapper, $resultMap);
        $plans = [];

        foreach ($relationIds as $relationId) {
            $config = $allConfigs[$relationId] ?? null;
            if ($config === null) {
                continue;
            }
            $plans[$relationId] = $this->buildEvictionPlan(
                $mapper, $resultMap, $config,
                $statements, $fieldsVar, $mutationKind, $snapshotAvailable,
            );
        }
        return $plans;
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
