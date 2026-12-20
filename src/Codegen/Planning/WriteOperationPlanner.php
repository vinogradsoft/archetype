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
    public function __construct(
        private CollectionCacheMutationPlanner $mutations,
        private EntityCacheRefreshPlanner $refresh = new EntityCacheRefreshPlanner(),
    ) {}

    /** @return array<string, MapWritePlan> */
    public function plan(LinkedMapping $linked, CollectionCachePlan $cache): array
    {
        $mapper = $linked->mapper;
        $graph = $linked->graph;
        // An owner may be declared before the child whose snapshot mask it needs.
        $plans = $fields = $updates = [];
        foreach ($mapper->getResultMaps() as $id => $map) {
            $updates[$id] = $this->statements($mapper, $map->getUpdateIds(), StatementIr::KIND_UPDATE);
            $fields[$id] = UpdateFieldPlanner::plan($mapper, $map, $updates[$id]);
        }
        $relations = new RelationWritePlanner($mapper, $graph, $linked->symbols, $fields);
        foreach ($mapper->getResultMaps() as $id => $map) {
            $inserts = $this->statements($mapper, $map->getInsertIds(), StatementIr::KIND_INSERT);
            $deletes = $this->statements($mapper, $map->getDeleteIds(), StatementIr::KIND_DELETE);
            $plans[$id] = new MapWritePlan(
                $fields[$id],
                $relations->plan($map),
                $this->operation($mapper, $map, $graph, $cache, $inserts),
                $this->operation($mapper, $map, $graph, $cache, $updates[$id], $fields[$id]),
                $this->operation($mapper, $map, $graph, $cache, $deletes),
                $graph->enabled && $map->getCacheUsage() === ResultMapIr::CACHE_USAGE_READ_WRITE
                    ? $this->refresh->plan($mapper, $map) : null,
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

    /** @param list<StatementIr> $statements */
    private function operation(
        MapperIr $mapper,
        ResultMapIr $map,
        WriteGraph $graph,
        CollectionCachePlan $cache,
        array $statements,
        ?UpdateFieldPlan $fields = null,
    ): ?WriteOperationPlan {
        if ($statements === []) {
            return null;
        }
        $kind = $statements[0]->kind;
        $client = $statements[0]->client;
        $tracksIdentity = $map->getIdProperties() !== [];
        $steps = [];
        foreach ($statements as $index => $statement) {
            if ($client !== $statement->client) {
                $client = null;
            }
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
                $id, $viaMapper, $viaMapper ? $graph->dmlMethod($id) : $id,
                $this->arguments($mapper, $map, $statement, $mask !== null),
                $mask,
                restrictPartialMask: $mask !== null && $mask != $fields->allowlist,
                checkSnapshot: $tracksIdentity && $index > 0 && $kind !== StatementIr::KIND_DELETE,
                checkRowCount: $statement->update->optimisticLock ?? false,
                version: $version,
            );
        }
        $evictions = $this->mutations->planWriteGraphEmission($mapper, $map, $cache, $kind);
        $collectionMask = $evictions !== [] && $fields !== null && $fields->masks !== []
            ? array_replace([], ...array_values($fields->masks)) : null;
        $snapshot = match (true) {
            !$tracksIdentity => SnapshotAction::NONE,
            $kind === StatementIr::KIND_DELETE => SnapshotAction::EVICT,
            default => SnapshotAction::REPLACE,
        };
        $partial = $fields !== null && $fields->fullOnlyStatement === null;
        return new WriteOperationPlan(
            $steps, $client, $snapshot,
            $partial ? ($tracksIdentity ? SnapshotAction::MERGE : SnapshotAction::NONE) : null,
            $evictions, $collectionMask, $partial ? $fields->optimisticVersion : null,
            $kind === StatementIr::KIND_INSERT ? InsertKeyPlanner::forGraph($mapper, $map, $statements[0]) : null,
        );
    }

    /** @return array<string, GraphArgument|string> */
    private function arguments(MapperIr $mapper, ResultMapIr $map, StatementIr $statement, bool $masked): array
    {
        $signature = $statement->signature
            ?? throw new \RuntimeException("CRUD graph requires interface method for statement '{$statement->id}'");
        $entityClass = ltrim($map->getType(), '\\');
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

        $id = $statement->write?->writeMapId;
        $write = $id === null ? null : $mapper->getWriteMap($id);
        $columns = $write !== null && ltrim($write->getType(), '\\') === $entityClass
            ? WriteMapColumnPlanner::properties($mapper, $write) : [];

        $arguments = [];
        foreach ($statement->getParamOrder() as $name) {
            $arguments[$name] = match (true) {
                $masked && $name === 'fields' => GraphArgument::FIELDS,
                $name === $entityParam => GraphArgument::ENTITY,
                $map->findField($name) !== null => $name,
                isset($columns[$name]) => $columns[$name],
                default => throw new \RuntimeException("Cannot map param '{$name}' for statement '{$statement->id}'"),
            };
        }
        return $arguments;
    }
}
