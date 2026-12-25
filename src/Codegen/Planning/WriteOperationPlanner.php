<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;

/** @internal Resolves graph calls without allocating PHP expressions or variable names. */
final readonly class WriteOperationPlanner
{
    /** @param array<string, SqlPlan> $queries */
    public function __construct(
        private CollectionCacheMutationPlanner $mutations,
        private SingleRowUpdatePlanner $updates,
        private array $queries,
    ) {}

    /** @return array<string, MapWritePlan> */
    public function plan(LinkedMapping $linked, CollectionCachePlan $cache): array
    {
        $mapper = $linked->mapper;
        // An owner may be declared before the child whose snapshot mask it needs.
        $plans = $fields = $updates = $policies = [];
        foreach ($mapper->getResultMaps() as $id => $map) {
            $updates[$id] = $this->statements($mapper, $map->getUpdateIds(), StatementIr::KIND_UPDATE);
            $policies[$id] = [];
            if ($linked->graph->policies) {
                foreach ([...$map->getInsertIds(), ...$map->getUpdateIds(), ...$map->getDeleteIds()] as $name) {
                    $statement = $linked->statements[$name]->statement;
                    $policy = GraphPolicyPlan::plan($linked, $map, $statement, $this->queries[$name]);
                    if ($policy !== null) {
                        $policies[$id][$name] = $policy;
                    }
                }
            }
            $fields[$id] = UpdateFieldPlanner::plan($linked, $map, $updates[$id], $policies[$id]);
        }
        $relations = new RelationWritePlanner($linked, $fields, $this->queries);
        foreach ($mapper->getResultMaps() as $id => $map) {
            $inserts = $this->statements($mapper, $map->getInsertIds(), StatementIr::KIND_INSERT);
            $deletes = $this->statements($mapper, $map->getDeleteIds(), StatementIr::KIND_DELETE);
            $refresh = null;
            if ($linked->graph->enabled && $map->getCacheUsage() === ResultMapIr::CACHE_USAGE_READ_WRITE) {
                $refresh = $linked->lookups[$map->getDiscriminatorRootId() ?? $id] ?? null;
            }
            $insert = $inserts === [] ? null : InsertKeyPlanner::forGraph($mapper, $map, $inserts, $fields[$id]);
            $methods = $linked->symbols->methods($map);
            $update = $this->operation($linked, $map, $cache, $updates[$id], $policies[$id], $fields[$id]);
            $plans[$id] = new MapWritePlan(
                $map, $fields[$id],
                $relations->plan($map, $insert),
                $this->operation($linked, $map, $cache, $inserts, $policies[$id], insert: $insert),
                $update,
                $this->operation($linked, $map, $cache, $deletes, $policies[$id]),
                $refresh,
                fullUpdateMethod: isset($linked->graph->relationUpdates[$id])
                    ? $methods->updateGraph : ($update === null ? null : $methods->updateSelf),
                partialUpdateMethod: isset($linked->graph->partialRelationUpdates[$id])
                    ? $methods->updateGraphFields : ($update === null ? null : $methods->updateFields),
            );
        }
        return $plans;
    }

    /**
     * @param string[] $ids
     * @return list<StatementIr>
     */
    private function statements(MapperIr $mapper, array $ids, string $kind): array
    {
        $statements = [];
        foreach ($ids as $id) {
            $statement = $mapper->getStatement($id) ?? throw new \RuntimeException("Missing statement '{$id}'");
            if ($statement->kind !== $kind) {
                throw new \RuntimeException("Statement '{$id}' must be <{$kind}>");
            }
            $statements[] = $statement;
        }
        return $statements;
    }

    /**
     * @param list<StatementIr> $statements
     * @param array<string, GraphPolicyPlan> $policies
     */
    private function operation(
        LinkedMapping $linked,
        ResultMapIr $map,
        CollectionCachePlan $cache,
        array $statements,
        array $policies,
        ?UpdateFieldPlan $fields = null,
        ?GraphInsertPlan $insert = null,
    ): ?WriteOperationPlan {
        if ($statements === []) {
            return null;
        }
        $mapper = $linked->mapper;
        $kind = $statements[0]->kind;
        $clients = [];
        $tracksIdentity = $map->getIdProperties() !== [];
        $steps = [];
        foreach ($statements as $index => $statement) {
            $clients[$statement->client] = $statement->client;
            $id = $statement->id;
            $mask = $fields->masks[$id] ?? null;
            $viaMapper = WriteGraph::usesMapper($map, $statement);
            $property = $statement->update?->versionProperty;
            $version = null;
            if ($property !== null) {
                $version = PropertyAccessPlanner::field($mapper, $map, $property);
                (new PropertyAccessPlanner($map))->checkWrite($version, mutable: true);
            }
            $steps[] = new GraphWriteStep(
                $id, $viaMapper, $viaMapper ? $linked->graph->dmlMethod($id) : $id,
                $this->arguments($linked, $map, $statement, $mask !== null, $policies[$id] ?? null),
                $mask,
                // The allowlist is the union of all statement masks, regardless of order.
                restrictPartialMask: $mask !== null && count($mask) !== count($fields->allowlist),
                checkSnapshot: $tracksIdentity && $index > 0 && $kind !== StatementIr::KIND_DELETE,
                checkRowCount: $statement->update->optimisticLock ?? false,
                version: $version,
                policy: $policies[$id] ?? null,
            );
        }
        $upsert = $insert !== null && array_any($statements, static fn(StatementIr $s) => $s->insert?->upsert !== null);
        // The statement covers both outcomes, including keys assigned by RETURNING.
        $evictions = $upsert ? [] : $this->mutations->planWriteGraphEmission($map, $cache, $statements, $insert);
        $collectionMask = $evictions !== [] && $fields !== null && $fields->masks !== []
            ? array_replace([], ...array_values($fields->masks)) : null;
        $singleRow = $tracksIdentity && $fields !== null && count($steps) === 1
            ? $this->updates->plan($map, $fields, $steps[0]) : null;
        $snapshot = match (true) {
            $upsert && $tracksIdentity => SnapshotAction::UNCONFIRMED,
            $tracksIdentity && $kind === StatementIr::KIND_DELETE => SnapshotAction::EVICT,
            default => SnapshotAction::forWrite($tracksIdentity, partial: $singleRow !== null),
        };
        $partial = $fields !== null && $fields->fullOnlyStatement === null;
        return new WriteOperationPlan(
            $steps, array_values($clients), $snapshot,
            $partial ? SnapshotAction::forWrite($tracksIdentity, partial: true) : null,
            $evictions, $collectionMask, $partial ? $fields->optimisticVersion : null,
            $insert, $singleRow,
        );
    }

    /** @return array<string, GraphArgument|string> */
    private function arguments(
        LinkedMapping $linked,
        ResultMapIr $map,
        StatementIr $statement,
        bool $masked,
        ?GraphPolicyPlan $policy,
    ): array {
        $signature = $statement->signature
            ?? throw new \RuntimeException("CRUD graph requires interface method for statement '{$statement->id}'");
        $entityClass = $linked->resultColumns[$map->getId()]->type;
        $entityParam = null;
        foreach ($signature->parameters as $name => $type) {
            $typeName = $type->className();
            if ($typeName === null) {
                continue;
            }
            if ($typeName !== $entityClass) {
                throw new \RuntimeException("Unsupported param type '{$typeName}' in statement '{$statement->id}'");
            }
            if ($entityParam !== null) {
                throw new \RuntimeException("Multiple entity params in statement '{$statement->id}'");
            }
            $entityParam = $name;
        }

        $columns = $linked->writeFor($statement->id, $map)->properties ?? [];
        $arguments = [];
        foreach ($statement->getParamOrder() as $name) {
            $arguments[$name] = $policy->arguments[$name] ?? match (true) {
                $masked && $name === 'fields' => GraphArgument::FIELDS,
                $name === $entityParam => GraphArgument::ENTITY,
                $map->findField($name) !== null => $name,
                isset($columns[$name]) => $columns[$name],
                in_array($name, $statement->insert->selectKey->inputs->params ?? [], true) => throw new StatementPlanException(
                    $statement, "Cannot map graph parameter '{$name}' for selectKey in insert '{$statement->id}'. "
                    . 'Use a mapped field or a write context parameter.',
                ),
                default => throw new \RuntimeException("Cannot map param '{$name}' for statement '{$statement->id}'"),
            };
        }
        return $arguments;
    }
}
