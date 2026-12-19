<?php
declare(strict_types=1);

namespace Archetype\Codegen\Generator;

use Archetype\Codegen\Generator\Planner\BatchEvictionPlan;
use Archetype\Codegen\Generator\Planner\CollectionCacheMutationPlanner;
use Archetype\Codegen\Generator\Planner\CollectionCachePlan;
use Archetype\Codegen\Generator\Planner\CrudEvictionPlan;
use Archetype\Codegen\Generator\Planner\CrudResolutionAvailability;
use Archetype\Codegen\Generator\Planner\CrudSide;
use Archetype\Codegen\Generator\Planner\DirectWritePlan;
use Archetype\Codegen\Generator\Planner\RelationEvictionPlan;
use Archetype\Codegen\Generator\Planner\RelationMutationEmissionPath;
use Archetype\Codegen\Generator\Planner\SnapshotAction;
use Archetype\Codegen\Generator\Planner\StatementKeyPlanner;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/**
 * Validate each direct write by constructing the exact plan that the renderer will consume.
 *
 * @phpstan-import-type RelationMutation from CollectionCachePlan
 * @phpstan-import-type RelationConfig from CollectionCachePlan
 */
final readonly class L2CollectionCacheContractValidator
{
    private CollectionCacheMutationPlanner $mutations;

    public function __construct(GeneratorContext $context, CollectionKeyResolver $keys = new CollectionKeyResolver())
    {
        $this->mutations = new CollectionCacheMutationPlanner($context, $keys);
    }

    public function assertStatementContracts(MapperIr $mapper, CollectionCachePlan $cache): DirectWritePlan
    {
        $owners = $this->crud($mapper, $cache, CrudSide::OWNER);
        $relations = [];
        foreach ($cache->mutationsByStatement as $statementId => $bindings) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($bindings as $binding) {
                $relations[$statementId][] = $this->relation($mapper, $statement, $binding);
            }
        }
        return new DirectWritePlan($owners, $relations, $this->crud($mapper, $cache, CrudSide::TARGET));
    }

    /** @return array<string, list<CrudEvictionPlan>> */
    private function crud(MapperIr $mapper, CollectionCachePlan $cache, CrudSide $side): array
    {
        $statements = $side === CrudSide::OWNER ? $cache->ownerCrudByStatement : $cache->targetCrudByStatement;
        $plans = [];
        foreach ($statements as $statementId => $bindings) {
            $statement = $this->requireStatement($mapper, $statementId);
            foreach ($bindings as ['relationId' => $relationId, 'mapId' => $mapId]) {
                $map = $mapper->getResultMap($mapId)
                    ?? throw new \RuntimeException("Unknown {$side->value} resultMap id: {$mapId}");
                $plans[$statementId][] = $this->eviction($mapper, $statement, $map, $side, $cache->relations[$relationId]);
            }
        }
        return $plans;
    }

    /** @param RelationConfig $config */
    private function eviction(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $map,
        CrudSide $side,
        array $config,
    ): CrudEvictionPlan {
        $owner = $side === CrudSide::OWNER;
        $order = $config['paramOrder'];
        $columns = $config['paramColumns'];
        $properties = $owner ? $config['ownerProperties'] : $config['targetProperties'];
        $id = $config['relationId'];
        if ($order === [] || count($columns) !== count($order) || ($owner && $properties === null)) {
            $this->failCollectionCacheMutation($statement, $id, "{$side->value} CRUD relation config");
        }

        $sources = new StatementKeyPlanner($mapper, $statement, $map);
        $current = $sources->current($order, $properties, $owner ? null : $columns);
        $delete = $statement->getKind() === StatementIr::KIND_DELETE;
        $fields = $identity = $where = $lookup = $args = null;
        if ($statement->getKind() !== StatementIr::KIND_INSERT) {
            if ($properties !== null) {
                $fields = CollectionKeyColumnCandidates::forSnapshot($mapper, $map, $order, $columns, $properties);
            }
            if ($fields !== null || $delete) {
                $identity = $sources->identity();
            }
            $tokens = $this->mutations->planCrudWhereOldRecovery($mapper, $statement, $map, $order, $columns, $properties);
            $where = $tokens !== null ? $sources->previous($tokens) : null;
            $lookup = $this->mutations->planLookupOldRecovery(
                $mapper, $statement, $map, $order, $columns, $properties,
                $owner ? $config['ownerLookup'] : $config['targetLookup'],
            );
            $args = $lookup !== null ? $sources->lookup($lookup) : null;
        }

        $emission = $this->mutations->planCrudEmission(
            $mapper, $statement, $map, $config,
            new CrudResolutionAvailability(
                currentResolved: $current !== null,
                snapshotOldResolved: $identity !== null && $fields !== null,
                whereOldResolved: $where !== null,
                lookupOldResolved: $args !== null,
            ),
            $side,
        );
        // Only graph writes publish new snapshots. Direct moves invalidate the previous one.
        $snapshot = match (true) {
            $identity === null => SnapshotAction::NONE,
            $delete => SnapshotAction::REMOVE,
            $emission->removesChangedSnapshot() => SnapshotAction::REMOVE_IF_KEY_CHANGED,
            default => SnapshotAction::NONE,
        };
        $path = $emission->path;
        return new CrudEvictionPlan(
            $id, $map, $order, $emission, $current, $identity,
            $path->usesSnapshot() ? $fields : null,
            $path->usesLookup() ? $args : $where,
            $path->usesLookup() ? $lookup : null,
            $snapshot,
        );
    }

    /** @param RelationMutation $binding */
    private function relation(MapperIr $mapper, StatementIr $statement, array $binding): RelationEvictionPlan|BatchEvictionPlan
    {
        $id = $binding['relationId'];
        $kind = $binding['mutationType'];
        $order = $binding['paramOrder'];
        $columns = $binding['paramColumns'];
        if ($order === [] || count($columns) !== count($order)) {
            $this->failCollectionCacheMutation($statement, $id, 'relation mutation param mapping');
        }

        $owner = $mapper->getResultMap($binding['ownerMapId'])
            ?? throw new \RuntimeException("Unknown owner resultMap id: {$binding['ownerMapId']}");
        $batch = $binding['batchParam'] ?? '';
        $target = $mapper->getResultMap($binding['targetMapId']);
        if ($batch !== '') {
            if ($target === null) {
                $this->failCollectionCacheMutation($statement, $id, "relation mutation '{$kind}' key recovery");
            }
            return $this->batch($mapper, $statement, $target, $binding, $batch);
        }

        $ownerKey = (new StatementKeyPlanner($mapper, $statement, $owner))->current($order, $binding['ownerProperties']);
        $targetKey = $lookup = $args = null;
        if ($ownerKey === null && $target !== null) {
            $sources = new StatementKeyPlanner($mapper, $statement, $target);
            $targetKey = $sources->current($order, $binding['targetProperties']);
            if ($targetKey === null && $kind !== 'link') {
                $lookup = $this->mutations->planLookupOldRecovery(
                    $mapper, $statement, $target, $order, $columns, $binding['targetProperties'], $binding['targetLookup'],
                );
                $args = $lookup !== null ? $sources->lookup($lookup) : null;
            }
        }

        $path = $this->mutations->planRelationMutationEmission(
            $ownerKey !== null, $targetKey !== null, $args !== null, $kind, $id, $statement->getId(),
        );
        return match ($path) {
            RelationMutationEmissionPath::OWNER_CURRENT => new RelationEvictionPlan($id, $owner, $order, $path, $ownerKey),
            RelationMutationEmissionPath::TARGET_CURRENT => new RelationEvictionPlan($id, $target, $order, $path, $targetKey),
            RelationMutationEmissionPath::TARGET_LOOKUP => new RelationEvictionPlan($id, $target, $order, $path, $args, $lookup),
        };
    }

    /** @param RelationMutation $binding */
    private function batch(
        MapperIr $mapper,
        StatementIr $statement,
        ResultMapIr $target,
        array $binding,
        string $param,
    ): BatchEvictionPlan {
        $kind = $binding['mutationType'];
        $order = $binding['paramOrder'];
        $properties = $binding['targetProperties'];
        $current = $this->mutations->planCurrentKey($mapper, $target, $order, $properties);
        $lookup = null;
        if ($kind !== 'link' && $kind !== 'insert_batch') {
            $lookup = $this->mutations->planLookupOldRecovery(
                $mapper, $statement, $target, $order, $binding['paramColumns'], $properties, $binding['targetLookup'],
            );
        }
        $emission = $this->mutations->planBatchEmission(
            $mapper, $statement, $target, $binding, $current !== null, $lookup !== null, $kind,
        );
        return new BatchEvictionPlan($binding['relationId'], $target, $order, $param, $kind, $emission->path, $current, $lookup);
    }

    private function requireStatement(MapperIr $mapper, string $statementId): StatementIr
    {
        return $mapper->getStatement($statementId) ?? throw new \RuntimeException("Missing statement '{$statementId}'");
    }

    private function failCollectionCacheMutation(StatementIr $statement, string $relationId, string $context): never
    {
        throw new \RuntimeException(
            "Cached collection relation '{$relationId}' requires deterministic collection-key invalidation for {$context}. Statement '{$statement->getId()}'."
        );
    }
}
