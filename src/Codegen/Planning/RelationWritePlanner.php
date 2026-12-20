<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Php\GeneratedNames;
use Archetype\Codegen\Php\MapperSymbols;

/** @internal Bind parameters before deciding whether a relation write needs to read the child objects. */
final readonly class RelationWritePlanner
{
    /** @param array<string, UpdateFieldPlan> $fields */
    public function __construct(
        private MapperIr $mapper,
        private WriteGraph $graph,
        private MapperSymbols $symbols,
        private array $fields,
    ) {}

    public function plan(ResultMapIr $owner): RelationWritePlan
    {
        $id = $owner->getId();
        $deletes = $owner->getDeleteIds() !== [];
        $links = $targets = $detach = $orphanOwners = $orphanItems = [];
        $reads = $changes = [];
        foreach ([...$owner->getAssociations(), ...$owner->getCollections()] as $relation) {
            if ($relation->getOwnership() === RelationMapIr::OWNERSHIP_OWNED) {
                $targets[$relation->getProperty()] = $this->target($owner, $relation);
                continue;
            }
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                continue;
            }
            $target = $this->target($owner, $relation);
            $link = $this->step($owner, $relation, $target, (string)$relation->getLinkId(), StatementIr::KIND_INSERT);
            $byOwner = $unlink = null;
            if (($remove = $relation->getUnlinkByOwnerId()) !== null) {
                $byOwner = $this->step($owner, $relation, $target, $remove);
                if ($byOwner->needsChild) {
                    throw new \RuntimeException(
                        "unlinkByOwner statement '{$remove}' requires relation '{$relation->getProperty()}' to avoid child params"
                    );
                }
            } elseif ($deletes && ($remove = $relation->getUnlinkId()) !== null) {
                $unlink = $this->step($owner, $relation, $target, $remove);
            }
            $links[] = ['link' => $link, 'unlinkByOwner' => $byOwner, 'unlink' => $unlink];
            $position = count($links);
            // A lazy collection may read the very rows another unlink is about to delete.
            $prepare = $byOwner !== null && $target !== null && $link->needsChild;
            if ($prepare) {
                $reads[] = new LinkUpdateStep(LinkAction::ReadAndValidate, $link, $position);
            }
            if ($byOwner !== null) {
                $changes[] = new LinkUpdateStep(LinkAction::UnlinkByOwner, $byOwner, $position);
            }
            $changes[] = new LinkUpdateStep(LinkAction::Link, $link, $position, $prepare);
        }

        $owned = $this->graph->owned[$id];
        $inserts = $owner->getInsertIds() !== [];
        if ($deletes) {
            foreach ($owned['detach'] as $relation) {
                $target = $targets[$relation->getProperty()];
                if (($batch = $relation->getDetachBatchId()) !== null) {
                    $detach[] = $this->batch($relation, $target, OwnedAction::Detach, $batch);
                } elseif (($remove = $relation->getDetachId()) !== null) {
                    $detach[] = $this->step($owner, $relation, $target, $remove, evict: true);
                }
            }
        }
        foreach ($this->graph->orphanOwners[$id] ?? [] as $relation) {
            $property = $relation->getProperty();
            $method = GeneratedNames::orphanRemoval($owner->getType(), $property, byOwner: true);
            $orphanOwners[$method] = $this->step(
                $owner, $relation, $targets[$property], (string)$relation->getOrphanRemovalByOwnerId(),
                StatementIr::KIND_DELETE, evict: true, ownerOnly: true,
            );
        }
        $deleteBefore = $deletes ? $this->owned($owned['delete_before'], $targets, OwnedAction::Delete) : [];
        $deleteAfter = $deletes ? $this->owned($owned['delete_after'], $targets, OwnedAction::Delete) : [];
        if (isset($this->graph->orphanItems[$id])) {
            // Orphans can also be removed without a delete statement on the owner.
            $cascade = [];
            foreach ([...$deleteBefore, ...$deleteAfter] as $step) {
                $cascade[$step->relation->getProperty()] = $step;
            }
            foreach ($this->graph->orphanItems[$id] as $relation) {
                $property = $relation->getProperty();
                $method = GeneratedNames::orphanRemoval($owner->getType(), $property);
                $orphanItems[$method] = $cascade[$property] ?? $this->child($relation, $targets[$property], OwnedAction::Delete);
            }
        }
        return new RelationWritePlan(
            links: $links,
            linkUpdates: [...$reads, ...$changes],
            detach: $detach,
            orphanOwners: $orphanOwners,
            orphanItems: $orphanItems,
            insertBefore: $inserts ? $this->owned($owned['insert_before'], $targets, OwnedAction::Insert) : [],
            insertAfter: $inserts ? $this->owned($owned['insert_after'], $targets, OwnedAction::Insert) : [],
            updateBefore: $this->owned($owned['update_before'], $targets, OwnedAction::Update),
            updateAfter: $this->owned($owned['update_after'], $targets, OwnedAction::Update),
            deleteBefore: $deleteBefore,
            deleteAfter: $deleteAfter,
        );
    }

    private function target(ResultMapIr $owner, RelationMapIr $relation): ?RelationWriteTarget
    {
        $maps = $this->graph->targets($owner, $relation);
        if ($maps === []) {
            return null;
        }
        $types = array_map(static fn(ResultMapIr $map): string => ltrim($map->getType(), '\\'), $maps);
        $lazy = $relation->isLazy() && $relation->getKind() === RelationMapIr::KIND_ASSOCIATION;
        return new RelationWriteTarget($maps[0], $types, $lazy ? RelationQuery::key($owner, $relation) : null);
    }

    /**
     * @param list<RelationMapIr> $relations
     * @param array<string, RelationWriteTarget|null> $targets
     * @return list<OwnedBatchWriteStep|OwnedChildWriteStep>
     */
    private function owned(array $relations, array $targets, OwnedAction $action): array
    {
        $steps = [];
        foreach ($relations as $relation) {
            $steps[] = $this->child($relation, $targets[$relation->getProperty()], $action);
        }
        return $steps;
    }

    private function child(
        RelationMapIr $relation,
        ?RelationWriteTarget $target,
        OwnedAction $action,
    ): OwnedBatchWriteStep|OwnedChildWriteStep {
        if ($target === null) {
            throw new \LogicException("Missing target for owned relation '{$relation->getProperty()}'");
        }
        $batch = match ($action) {
            OwnedAction::Insert => $relation->getInsertBatchId(),
            OwnedAction::Update => $relation->getUpdateBatchId(),
            OwnedAction::Delete => $relation->getDeleteBatchId(),
            OwnedAction::Detach => throw new \LogicException('Detach uses a relation statement'),
        };
        if ($batch !== null) {
            return $this->batch($relation, $target, $action, $batch);
        }
        $methods = $this->symbols->methods($target->map);
        $dispatch = $target->map->hasDiscriminator();
        $method = match ($action) {
            OwnedAction::Insert => $dispatch ? 'insertGraph' : $methods->insertGraph,
            OwnedAction::Update => $dispatch ? 'updateGraph' : $methods->updateGraph,
            OwnedAction::Delete => $dispatch ? 'deleteGraph' : $methods->deleteGraph,
        };
        return new OwnedChildWriteStep($relation, $target, $method);
    }

    private function batch(
        RelationMapIr $relation,
        ?RelationWriteTarget $target,
        OwnedAction $action,
        string $id,
    ): OwnedBatchWriteStep {
        if ($target === null) {
            throw new \LogicException("Missing target for batch '{$id}'");
        }
        $kind = match ($action) {
            OwnedAction::Insert => StatementIr::KIND_INSERT,
            OwnedAction::Update => StatementIr::KIND_UPDATE,
            OwnedAction::Delete => StatementIr::KIND_DELETE,
            OwnedAction::Detach => null,
        };
        return OwnedBatchPlanner::plan(
            $relation, $target, $action, $this->statement($id, $kind), $this->fields[$target->map->getId()],
        );
    }

    private function statement(string $id, ?string $kind): StatementIr
    {
        $statement = $this->mapper->getStatement($id) ?? throw new \RuntimeException("Missing statement '{$id}'");
        if ($kind !== null && $statement->kind !== $kind) {
            throw new \RuntimeException("Statement '{$id}' must be <{$kind}>");
        }
        if ($kind === null && !in_array($statement->kind, [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
            throw new \RuntimeException("Detach statement '{$id}' must be <update> or <delete>");
        }
        return $statement;
    }

    private function step(
        ResultMapIr $owner,
        RelationMapIr $relation,
        ?RelationWriteTarget $target,
        string $id,
        ?string $kind = null,
        bool $evict = false,
        bool $ownerOnly = false,
    ): RelationWriteStep {
        $statement = $this->statement($id, $kind);
        $signature = $statement->signature
            ?? throw new \RuntimeException("CRUD graph requires interface method for statement '{$id}'");
        $ownerType = ltrim($owner->getType(), '\\');
        // An owner-only predicate still needs its target for eviction, never for argument binding.
        $childMap = $ownerOnly ? null : $target?->map;
        $childType = $childMap !== null ? ltrim($childMap->getType(), '\\') : null;
        $ownerParam = $childParam = null;
        foreach ($signature->parameters as $name => $type) {
            $class = $type->className();
            if ($class === null) {
                continue;
            }
            if ($class === $ownerType) {
                if ($ownerParam !== null) {
                    throw new \RuntimeException("Multiple owner params in statement '{$id}'");
                }
                $ownerParam = $name;
            } elseif ($class === $childType) {
                if ($childParam !== null) {
                    throw new \RuntimeException("Multiple child params in statement '{$id}'");
                }
                $childParam = $name;
            } else {
                throw new \RuntimeException("Unsupported param type '{$class}' in statement '{$id}'");
            }
        }

        $writeId = $statement->write?->writeMapId;
        $write = $writeId !== null ? $this->mapper->getWriteMap($writeId) : null;
        $columns = WriteMapColumnPlanner::properties($this->mapper, $write);
        $writeType = $write === null ? null : ltrim($write->getType(), '\\');
        $writeOwner = $writeType === $ownerType;
        $writeChild = $writeType !== null && $writeType === $childType;
        if ($writeOwner && $writeChild) {
            $writeOwner = $statement->write->writeParam === $ownerParam;
            $writeChild = !$writeOwner && $statement->write->writeParam === $childParam;
        }

        $arguments = [];
        $needsChild = false;
        foreach ($statement->getParamOrder() as $param) {
            $property = null;
            if ($param === $ownerParam || $param === $childParam) {
                $child = $param === $childParam;
            } else {
                $onOwner = $owner->findField($param) !== null;
                $onChild = $childMap?->findField($param) !== null;
                if ($onOwner !== $onChild) {
                    $child = $onChild;
                    $property = $param;
                } elseif (isset($columns[$param]) && ($writeOwner || $writeChild)) {
                    $child = $writeChild;
                    $property = $columns[$param];
                } elseif (isset($columns[$param]) && $writeType === $ownerType && $writeType === $childType) {
                    throw new \RuntimeException("writeMap '{$writeId}' is ambiguous for statement '{$id}'");
                } elseif ($onOwner) {
                    throw new \RuntimeException("Ambiguous param '{$param}' for statement '{$id}'");
                } else {
                    throw new \RuntimeException("Cannot map param '{$param}' for statement '{$id}'");
                }
            }
            $arguments[$param] = ['child' => $child, 'property' => $property];
            $needsChild = $needsChild || $child;
        }
        $snapshot = match (true) {
            !$evict || $target === null || $target->map->getIdProperties() === [] => SnapshotAction::NONE,
            $needsChild => SnapshotAction::EVICT,
            default => SnapshotAction::EVICT_TYPE,
        };
        return new RelationWriteStep(
            $relation, $target, $id, $this->graph->dmlMethod($id), $arguments, $needsChild, $snapshot,
        );
    }
}
