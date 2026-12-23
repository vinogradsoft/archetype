<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\PrimaryKeyLookup;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\MappingException;

/**
 * @phpstan-import-type RelationConfig from CollectionCachePlan
 * @phpstan-import-type RelationMutation from CollectionCachePlan
 * @phpstan-type KeyConfig array{
 *     relationId:string, paramOrder:string[], paramColumns:array<string,string>,
 *     ownerProperties?:?array<string,string>, targetProperties?:?array<string,string>
 * }
 * @phpstan-type BatchConfig array{
 *     relationId:string, paramColumns?:array<string,string>, targetProperties?:?array<string,string>
 * }
 */
final readonly class CollectionCacheMutationPlanner
{
    private CollectionKeyResolver $keys;

    /** @param array<string, ParameterBindingPlan> $bindings */
    public function __construct(private LinkedMapping $linked, array $bindings)
    {
        $this->keys = new CollectionKeyResolver($linked, $bindings);
    }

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
     * @param list<StatementIr> $statements The owner's own writes in execution order.
     * @return list<CrudEvictionPlan>
     */
    public function planWriteGraphEmission(
        ResultMapIr $map,
        CollectionCachePlan $cache,
        array $statements,
        ?GraphInsertPlan $insert = null,
    ): array {
        // Relation statements and child writes schedule their own evictions.
        if ($statements === [] || !$cache->affectsType($map->getType())) {
            return [];
        }

        $type = $this->linked->resultColumns[$map->getId()]->type;
        $mutationKind = $statements[0]->kind;
        if ($mutationKind === StatementIr::KIND_UPDATE && $map->getIdProperties() === []) {
            $side = isset($cache->ownerIdsByType[$type]) ? CrudSide::OWNER : CrudSide::TARGET;
            $relations = $cache->ownerIdsByType[$type] ?? $cache->targetIdsByType[$type];
            throw (new MappingException(
                "Cached collection {$side->value} type '{$type}' requires deterministic write-graph key eviction context. "
                . 'Relations: ' . implode(', ', $relations)
            ))->inDefinition('resultMap', $map->getId());
        }
        // The DML already covers bound keys. Revisit only values assigned after the insert.
        $assigned = $mutationKind === StatementIr::KIND_INSERT ? ($insert === null ? [] : $insert->assignedProperties) : null;
        if ($assigned === []) {
            return [];
        }
        $plans = [];
        foreach (CrudSide::cases() as $side) {
            $ids = $side === CrudSide::OWNER
                ? ($cache->ownerIdsByType[$type] ?? [])
                : ($cache->targetIdsByType[$type] ?? []);
            foreach ($ids as $id) {
                $config = $cache->relations[$id];
                if ($assigned !== null && array_intersect($assigned, $this->keyProperties($config, $side) ?? []) === []) {
                    continue;
                }
                $config = CollectionCachePlan::forWrite($config, $side, $statements[0]);
                $plans[] = $this->planGraphRelation($map, $config, $side, $statements);
            }
        }
        return $plans;
    }

    /**
     * @param RelationConfig $config
     * @param non-empty-list<StatementIr> $statements
     */
    private function planGraphRelation(
        ResultMapIr $map,
        array $config,
        CrudSide $side,
        array $statements,
    ): CrudEvictionPlan {
        $mutationKind = $statements[0]->kind;
        $id = $config['relationId'];
        $order = $config['paramOrder'];
        $columns = $config['paramColumns'];
        $properties = $this->keyProperties($config, $side);
        if ($order === [] || $properties === null || count($columns) !== count($order)) {
            $this->failWriteGraphMutation($map, $id, "write-graph {$side->value} relation config");
        }

        $key = [];
        foreach ($order as $name) {
            $property = $properties[$name] ?? '';
            $column = $columns[$name] ?? '';
            if ($property === '' || $column === '') {
                $this->failWriteGraphMutation($map, $id, "write-graph {$side->value} key materialization");
            }
            $key[$name] = $property;
        }

        $deleteTarget = $side === CrudSide::TARGET && $mutationKind === StatementIr::KIND_DELETE;
        $snapshot = $where = $lookup = null;
        $writes = [];
        if ($mutationKind === StatementIr::KIND_UPDATE || $deleteTarget) {
            $snapshot = CollectionKeyColumnCandidates::forSnapshot(
                $this->linked->resultColumns[$map->getId()], $order, $columns, $properties,
            );
            if (!$deleteTarget) {
                $writes = $this->keys->keyWrites($map, $statements, $order, $columns, $properties, $id);
                $where = $this->writeGraphWhereProperties($map, $statements, $key, $columns);
            }
            if ($where === null) {
                $lookup = $this->planLookupOldRecovery(
                    $statements, $map, $order, $columns, $properties,
                    $side === CrudSide::OWNER ? $config['ownerLookup'] : $config['targetLookup'],
                );
            }
        }

        if ($where === null && $lookup === null && $writes !== []) {
            $config['paramColumns'] = $this->writeColumns($statements, $map, $properties, $columns);
        }
        return CrudEvictionPlan::resolve(
            $mutationKind, $map, $side, $config, StatementKeyPlan::forEntity($key), $snapshot,
            where: $where === null ? null : StatementKeyPlan::forEntity($where),
            lookup: $lookup === null ? null : StatementKeyPlan::forEntity(
                array_column($lookup->source->arguments, 'property', 'paramName'), $lookup,
            ),
            writes: $writes,
        ) ?? $this->failWriteGraphMutation($map, $id, "{$side->value} write-graph {$mutationKind} without deterministic old-key source");
    }

    /** @param RelationMutation $binding */
    public function planBatchRelation(
        StatementIr $statement,
        ResultMapIr $target,
        array $binding,
        string $param,
    ): BatchEvictionPlan {
        $kind = $binding['mutationType'];
        $order = $binding['paramOrder'];
        $properties = $binding['targetProperties'];
        $current = $this->planCurrentKey($target, $order, $properties);
        $lookup = null;
        if ($kind !== 'insert_batch') {
            $lookup = $this->planLookupOldRecovery(
                [$statement], $target, $order, $binding['paramColumns'], $properties, $binding['targetLookup'],
            );
        }
        $path = $this->planBatchEmission(
            $statement, $target, $binding, $current !== null, $lookup !== null, $kind,
        );
        $unchanged = [];
        if ($statement->write?->bulkParam !== null && $path === BatchEmissionPath::UPDATE_DUAL) {
            // Static per-item SQL may write just one part of a composite owner.
            $writes = $this->keys->keyWrites(
                $target, [$statement], $order, $binding['paramColumns'], $properties, $binding['relationId'],
            );
            if ($writes === []) {
                $path = BatchEmissionPath::UPDATE_STABLE_LOOKUP;
            } elseif (count($writes) < count($order)) {
                $unchanged = array_values(array_diff($order, array_keys($writes)));
                $current = new CurrentKeyPlan(array_intersect_key($current->paramProperties, $writes));
            }
        }
        $plan = new BatchEvictionPlan(
            $binding['relationId'], $target, $order, $param, $kind, $path,
            $path->usesCurrent() ? $current : null,
            $path->usesLookup() ? $lookup : null,
            $unchanged,
        );
        if ($statement->write?->bulkParam !== null) {
            $this->keys->verifyWrite($statement, $plan, $binding['paramColumns'], $properties ?? []);
        }
        return $plan;
    }

    /** @param BatchConfig $config */
    public function planBatchEmission(
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
        bool $currentResolved,
        bool $lookupResolved,
        string $mutationType,
    ): BatchEmissionPath {
        $relationId = $config['relationId'];

        if ($mutationType !== 'update_batch') {
            // Non-update: current wins over lookup; both null → fail
            if ($currentResolved) {
                return BatchEmissionPath::SINGLE_CURRENT;
            }
            if ($lookupResolved) {
                return BatchEmissionPath::SINGLE_LOOKUP;
            }
            throw new StatementPlanException(
                $statement,
                "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' is missing deterministic key recovery. Statement '{$statement->id}'."
            );
        }

        // Exact branch priority: dual > stable-current > stable-lookup > fail
        if ($currentResolved && $lookupResolved) {
            return BatchEmissionPath::UPDATE_DUAL;
        }
        $stableKey = $this->resolveBatchKeyStability($statement, $resultMap, $config);
        if ($stableKey && $currentResolved) {
            return BatchEmissionPath::UPDATE_STABLE_CURRENT;
        }
        if ($stableKey && $lookupResolved) {
            return BatchEmissionPath::UPDATE_STABLE_LOOKUP;
        }

        throw new StatementPlanException(
            $statement,
            "Cached collection relation '{$relationId}' batch mutation '{$mutationType}' cannot prove deterministic invalidation. Statement '{$statement->id}'."
        );
    }

    /** @param BatchConfig $config */
    private function resolveBatchKeyStability(
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
    ): bool {
        $paramColumns = is_array($config['paramColumns'] ?? null) ? $config['paramColumns'] : [];
        $targetProperties = $config['targetProperties'] ?? null;

        return !$this->keys->mutates(
            $statement, $resultMap, $paramColumns,
            is_array($targetProperties) ? $targetProperties : null,
        );
    }

    /** @param RelationMutation $binding */
    public function planSingleRelation(
        StatementIr $statement,
        array $binding,
        ResultMapIr $owner,
        ?ResultMapIr $target,
    ): RelationEvictionPlan {
        $id = $binding['relationId'];
        $order = $binding['paramOrder'];
        $kind = $binding['mutationType'];
        $key = (new StatementKeyPlanner($this->linked, $statement, $owner))->current($order, $binding['ownerProperties']);
        if ($key !== null) {
            return new RelationEvictionPlan($id, $owner, $order, RelationMutationEmissionPath::OWNER_CURRENT, $key);
        }
        if ($target !== null) {
            $sources = new StatementKeyPlanner($this->linked, $statement, $target);
            $key = $sources->current($order, $binding['targetProperties']);
            if ($key !== null) {
                return new RelationEvictionPlan($id, $target, $order, RelationMutationEmissionPath::TARGET_CURRENT, $key);
            }
            $lookup = $kind === 'link' ? null : $this->planLookupOldRecovery(
                [$statement], $target, $order, $binding['paramColumns'], $binding['targetProperties'], $binding['targetLookup'],
            );
            if ($lookup !== null && ($args = $sources->identity()?->forLookup($lookup)) !== null) {
                $this->keys->verifyIdentity($statement, $target, $id, $args);
                return new RelationEvictionPlan($id, $target, $order, RelationMutationEmissionPath::TARGET_LOOKUP, $args);
            }
        }

        throw StatementPlanException::collectionMutation($statement, $id, "relation mutation '{$kind}' key recovery");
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
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
    ): ?WhereOldKeyPlan {
        $inputs = [];

        foreach ($paramOrder as $paramName) {
            $column = $paramColumns[$paramName] ?? null;
            if (!is_string($column) || $column === '') {
                return null;
            }
            $property = is_array($properties) ? ($properties[$paramName] ?? null) : null;

            $input = $this->keys->previousInput(
                $statement, $resultMap, $column, $property, count($paramOrder) > 1,
            );
            if ($input === null) {
                return null;
            }
            $inputs[$paramName] = $input;
        }

        return new WhereOldKeyPlan($inputs);
    }

    /**
     * @param string[] $paramOrder
     * @param array<string, string>|null $properties
     */
    public function planCurrentKey(
        ResultMapIr $resultMap,
        array $paramOrder,
        ?array $properties,
    ): ?CurrentKeyPlan {
        if ($properties === null) {
            return null;
        }

        $read = $this->linked->resultColumns[$resultMap->getId()];
        $paramProperties = [];
        foreach ($paramOrder as $paramName) {
            $property = $properties[$paramName] ?? '';
            if (!$read->canReadPath($property)) {
                return null;
            }
            $paramProperties[$paramName] = $property;
        }

        return new CurrentKeyPlan($paramProperties);
    }

    /**
     * @param list<StatementIr> $statements The direct mutation or the active graph operation.
     * @param string[] $paramOrder
     * @param array<string, string> $paramColumns
     * @param array<string, string>|null $properties
     */
    public function planLookupOldRecovery(
        array $statements,
        ResultMapIr $resultMap,
        array $paramOrder,
        array $paramColumns,
        ?array $properties,
        ?PrimaryKeyLookup $lookup,
    ): ?LookupOldKeyPlan {
        if ($lookup === null || $lookup->mapId !== $resultMap->getId()) {
            return null;
        }
        if (!$this->keys->matchesWrites($lookup, $statements)) {
            return null;
        }
        $outputs = [];
        foreach ($paramOrder as $param) {
            $column = $paramColumns[$param] ?? '';
            if ($column === '') {
                return null;
            }
            $output = $this->keys->lookupColumn($statements, $resultMap, $column, $properties[$param] ?? null, $lookup);
            if ($output === null) {
                return null;
            }
            $outputs[$param] = $output;
        }
        return new LookupOldKeyPlan($lookup, $outputs);
    }

    /**
     * Each component must identify one previous property across the entire update chain.
     * Resolve aliases before comparing candidates, independently of PHP temporary names.
     *
     * @param list<StatementIr> $updates
     * @param array<string, string> $key
     * @param array<string, string> $columns
     * @return array<string, string>|null
     */
    private function writeGraphWhereProperties(
        ResultMapIr $map,
        array $updates,
        array $key,
        array $columns,
    ): ?array {
        $previous = [];
        foreach ($key as $name => $property) {
            $column = $columns[$name];
            foreach ($updates as $statement) {
                $entity = $statement->signature?->firstParameterOfClass($this->linked->resultColumns[$map->getId()]->type);
                if ($entity === null) {
                    continue;
                }
                $input = $this->keys->previousInput($statement, $map, $column, $property, count($key) > 1);
                if ($input === null || $input->root !== $entity || $input->read === null) {
                    continue;
                }
                $candidate = $input->property();
                if (isset($previous[$name]) && $previous[$name] !== $candidate) {
                    return null;
                }
                $previous[$name] = $candidate;
            }
            if (!isset($previous[$name])) {
                return null;
            }
        }
        return $previous;
    }

    private function failWriteGraphMutation(ResultMapIr $map, string $relationId, string $context): never
    {
        throw (new MappingException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}."
        ))->inDefinition('resultMap', $map->getId());
    }

    /**
     * @param KeyConfig $config
     * @param array<string, list<string>>|null $snapshotFields
     */
    public function planCrudEmission(
        StatementIr $statement,
        ResultMapIr $resultMap,
        array $config,
        CrudSide $side,
        ?StatementKeyPlan $current,
        ?StatementKeyPlan $identity,
        ?array $snapshotFields,
        ?StatementKeyPlan $where,
        ?StatementKeyPlan $lookup,
    ): CrudEvictionPlan {
        $paramOrder = $config['paramOrder'];
        $paramColumns = $config['paramColumns'];
        $properties = $this->keyProperties($config, $side) ?? [];

        $writes = $this->keys->keyWrites(
            $resultMap, [$statement], $paramOrder, $paramColumns, $properties, $config['relationId'],
        );
        if ($where === null && $lookup === null && $writes !== []) {
            $config['paramColumns'] = $this->writeColumns([$statement], $resultMap, $properties, $paramColumns);
        }
        $emission = CrudEvictionPlan::resolve(
            $statement->kind, $resultMap, $side, $config, $current, $identity === null ? null : $snapshotFields,
            $where, $lookup, $writes, $identity,
        );
        if ($emission !== null) {
            $this->keys->verifyWrite($statement, $emission, $paramColumns, $properties);
            return $emission;
        }

        $reason = match ($statement->kind) {
            StatementIr::KIND_INSERT => 'insert key recovery',
            StatementIr::KIND_UPDATE => 'update without deterministic current key',
            default => 'CRUD fallback',
        };
        if ($statement->kind === StatementIr::KIND_UPDATE && $current !== null) {
            $reason = 'update without deterministic old-key source. Required columns [' . implode(', ', $config['paramColumns']) . ']';
        }
        throw StatementPlanException::collectionMutation($statement, $config['relationId'], "{$side->value} {$reason}");
    }

    /**
     * @param list<StatementIr> $statements
     * @param array<string,string> $properties
     * @param array<string,string> $columns
     * @return array<string,string>
     */
    private function writeColumns(array $statements, ResultMapIr $map, array $properties, array $columns): array
    {
        foreach ($statements as $statement) {
            $write = $this->linked->writeFor($statement->id, $map);
            foreach ($properties as $name => $property) {
                $columns[$name] = $write->byPath[$property] ?? $columns[$name];
            }
        }
        return $columns;
    }
}
