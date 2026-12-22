<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;

/**
 * Validate each direct write by constructing the exact plan that the renderer will consume.
 *
 * @phpstan-import-type RelationMutation from CollectionCachePlan
 * @phpstan-import-type RelationConfig from CollectionCachePlan
 */
final readonly class L2CollectionCacheContractValidator
{
    public function __construct(
        private LinkedMapping $linked,
        private CollectionCacheMutationPlanner $mutations,
    ) {}

    public function forStatement(StatementIr $statement, CollectionCachePlan $cache): DirectWritePlan
    {
        if ($cache->relations === []) {
            static $empty = new DirectWritePlan([], [], []);
            return $empty;
        }
        $owners = $this->crud($statement, $cache, CrudSide::OWNER);
        $relations = [];
        foreach ($cache->mutationsByStatement[$statement->id] ?? [] as $binding) {
            $relations[] = $this->relation($statement, $binding);
        }
        return new DirectWritePlan($owners, $relations, $this->crud($statement, $cache, CrudSide::TARGET));
    }

    /** @return list<CrudEvictionPlan> */
    private function crud(StatementIr $statement, CollectionCachePlan $cache, CrudSide $side): array
    {
        $statements = $side === CrudSide::OWNER ? $cache->ownerCrudByStatement : $cache->targetCrudByStatement;
        $plans = [];
        foreach ($statements[$statement->id] ?? [] as ['relationId' => $relationId, 'mapId' => $mapId]) {
            $map = $this->linked->resultColumns[$mapId]->map
                ?? throw new \RuntimeException("Unknown {$side->value} resultMap id: {$mapId}");
            $plans[] = $this->eviction($statement, $map, $side, $cache->relations[$relationId]);
        }
        return $plans;
    }

    /** @param RelationConfig $config */
    private function eviction(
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
            throw StatementPlanException::collectionMutation($statement, $id, "{$side->value} CRUD relation config");
        }

        $sources = new StatementKeyPlanner($this->linked, $statement, $map);
        $current = $sources->current($order, $properties, $owner ? null : $columns);
        $delete = $statement->kind === StatementIr::KIND_DELETE;
        $fields = $identity = $where = $args = null;
        if ($statement->kind !== StatementIr::KIND_INSERT) {
            if ($properties !== null) {
                $fields = CollectionKeyColumnCandidates::forSnapshot(
                    $this->linked->resultColumns[$map->getId()], $order, $columns, $properties,
                );
            }
            $tokens = $this->mutations->planCrudWhereOldRecovery($statement, $map, $order, $columns, $properties);
            $where = $tokens !== null ? $sources->previous($tokens) : null;
            $lookup = $this->mutations->planLookupOldRecovery(
                [$statement], $map, $order, $columns, $properties,
                $owner ? $config['ownerLookup'] : $config['targetLookup'],
            );
            $needsKey = $fields !== null || $delete;
            $key = $needsKey || $lookup !== null ? $sources->identity() : null;
            $identity = $needsKey ? $key : null;
            $args = $lookup === null ? null : $key?->forLookup($lookup);
        }

        return $this->mutations->planCrudEmission(
            $statement, $map, $config, $side, $current, $identity, $fields, $where, $args,
        );
    }

    /** @param RelationMutation $binding */
    private function relation(StatementIr $statement, array $binding): RelationEvictionPlan|BatchEvictionPlan
    {
        $id = $binding['relationId'];
        $kind = $binding['mutationType'];
        $order = $binding['paramOrder'];
        $columns = $binding['paramColumns'];
        if ($order === [] || count($columns) !== count($order)) {
            throw StatementPlanException::collectionMutation($statement, $id, 'relation mutation param mapping');
        }

        $owner = $this->linked->resultColumns[$binding['ownerMapId']]->map
            ?? throw new \RuntimeException("Unknown owner resultMap id: {$binding['ownerMapId']}");
        $batch = $binding['batchParam'] ?? '';
        $target = $this->linked->resultColumns[$binding['targetMapId']]->map ?? null;
        if ($batch !== '') {
            if ($target === null) {
                throw StatementPlanException::collectionMutation($statement, $id, "relation mutation '{$kind}' key recovery");
            }
            return $this->batch($statement, $target, $binding, $batch);
        }

        return $this->mutations->planSingleRelation($statement, $binding, $owner, $target);
    }

    /** @param RelationMutation $binding */
    private function batch(
        StatementIr $statement,
        ResultMapIr $target,
        array $binding,
        string $param,
    ): BatchEvictionPlan {
        $kind = $binding['mutationType'];
        $order = $binding['paramOrder'];
        $properties = $binding['targetProperties'];
        $current = $this->mutations->planCurrentKey($target, $order, $properties);
        $lookup = null;
        if ($kind !== 'link' && $kind !== 'insert_batch') {
            $lookup = $this->mutations->planLookupOldRecovery(
                [$statement], $target, $order, $binding['paramColumns'], $properties, $binding['targetLookup'],
            );
        }
        $path = $this->mutations->planBatchEmission(
            $statement, $target, $binding, $current !== null, $lookup !== null, $kind,
        );
        return new BatchEvictionPlan(
            $binding['relationId'], $target, $order, $param, $kind, $path,
            $path->usesCurrent() ? $current : null,
            $path->usesLookup() ? $lookup : null,
        );
    }
}
