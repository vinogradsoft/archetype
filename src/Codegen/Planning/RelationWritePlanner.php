<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\RelationQuery;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;
use Archetype\Codegen\Linking\LinkedMapping;
use Archetype\Codegen\Php\GeneratedNames;

/**
 * @internal Bind parameters before deciding whether a relation write needs to read the child objects.
 * @phpstan-import-type Step from RelationWritePlan
 */
final readonly class RelationWritePlanner
{
    /**
     * @param array<string, UpdateFieldPlan> $fields
     * @param array<string, SqlPlan> $queries
     */
    public function __construct(private LinkedMapping $linked, private array $fields, private array $queries) {}

    public function plan(ResultMapIr $owner, ?GraphInsertPlan $insert): RelationWritePlan
    {
        $id = $owner->getId();
        $deletes = $owner->getDeleteIds() !== [];
        $keyed = $owner->getIdProperties() !== [];
        $links = $unlinks = $targets = $detach = $orphanOwners = $orphanItems = [];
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
                $byOwner = $this->step($owner, $relation, $target, $remove, ownerOnly: true);
            } elseif ($deletes && ($remove = $relation->getUnlinkId()) !== null) {
                $unlink = $this->step($owner, $relation, $target, $remove);
            }
            $links[] = $link;
            if ($deletes && ($byOwner ?? $unlink) !== null) {
                $unlinks[] = $byOwner ?? $unlink;
            }
            $position = count($links);
            // A lazy collection may read the very rows another unlink is about to delete.
            $prepare = $byOwner !== null && $target !== null && $link->needsChild;
            if ($prepare) {
                $reads[] = new LinkUpdateStep(LinkAction::ReadAndValidate, $link, $position);
            }
            if ($byOwner !== null) {
                $changes[] = new LinkUpdateStep(LinkAction::UnlinkByOwner, $byOwner, $position);
                if ($keyed) {
                    $changes[] = CascadeGuard::CheckOwnerKey;
                }
            }
            $changes[] = new LinkUpdateStep(LinkAction::Link, $link, $position, $prepare);
        }

        $owned = $this->linked->graph->owned[$id];
        $inserts = $insert !== null;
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
        foreach ($this->linked->graph->orphanOwners[$id] ?? [] as $relation) {
            $property = $relation->getProperty();
            $method = GeneratedNames::orphanRemoval($owner->getType(), $property, byOwner: true);
            $orphanOwners[$method] = $this->step(
                $owner, $relation, $targets[$property], (string)$relation->getOrphanRemovalByOwnerId(),
                StatementIr::KIND_DELETE, evict: true, ownerOnly: true,
            );
        }
        $deleteBefore = $deletes ? $this->owned($owned['delete_before'], $targets, OwnedAction::Delete) : [];
        $deleteAfter = $deletes ? $this->owned($owned['delete_after'], $targets, OwnedAction::Delete) : [];
        if (isset($this->linked->graph->orphanItems[$id])) {
            // Orphans can also be removed without a delete statement on the owner.
            $cascade = [];
            foreach ([...$deleteBefore, ...$deleteAfter] as $step) {
                $cascade[$step->relation->getProperty()] = $step;
            }
            foreach ($this->linked->graph->orphanItems[$id] as $relation) {
                $property = $relation->getProperty();
                $method = GeneratedNames::orphanRemoval($owner->getType(), $property);
                $orphanItems[$method] = $cascade[$property] ?? $this->child($relation, $targets[$property], OwnedAction::Delete);
            }
        }
        $insertBefore = $inserts ? $this->owned($owned['insert_before'], $targets, OwnedAction::Insert) : [];
        $insertAfter = $inserts ? $this->owned($owned['insert_after'], $targets, OwnedAction::Insert) : [];
        $updateBefore = $this->owned($owned['update_before'], $targets, OwnedAction::Update);
        $updateAfter = $this->owned($owned['update_after'], $targets, OwnedAction::Update);

        // Full writes must reject a partial owner before the first child is changed.
        $guards = [];
        $self = $owner->getUpdateIds() !== [];
        if ($self && $updateBefore !== []) {
            $guards[] = CascadeGuard::RequireFullUpdateFields;
        }
        if ($keyed && isset($this->linked->graph->relationUpdates[$id]) && (!$self || $changes !== [] || $updateBefore !== [])) {
            $guards[] = CascadeGuard::ReadOwnerKey;
        }

        return new RelationWritePlan(
            insertBefore: self::checked($insertBefore, $keyed && $insert?->generatedProperty === null),
            insertAfter: $inserts ? [...$insertAfter, ...$links] : [],
            updateBefore: [...$guards, ...self::checked($reads, $keyed), ...self::checked($updateBefore, $keyed)],
            updateAfter: [...self::checked($updateAfter, $keyed && $changes !== []), ...$changes],
            deleteBefore: [
                ...self::checked($deleteBefore, $keyed),
                ...self::checked($unlinks, $keyed),
                ...self::checked($detach, $keyed),
            ],
            deleteAfter: $deleteAfter,
            orphanOwners: $orphanOwners,
            orphanItems: $orphanItems,
        );
    }

    /**
     * A child statement can run application code before the next group uses the owner's ID.
     * @param list<Step> $steps
     * @return list<Step>
     */
    private static function checked(array $steps, bool $check): array
    {
        if ($check && $steps !== []) {
            $steps[] = CascadeGuard::CheckOwnerKey;
        }
        return $steps;
    }

    private function target(ResultMapIr $owner, RelationMapIr $relation): ?RelationWriteTarget
    {
        $maps = $this->linked->graph->targets($owner, $relation);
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
        $methods = $this->linked->symbols->methods($target->map);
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
            $this->linked->graph->dmlMethod($id),
        );
    }

    private function statement(string $id, ?string $kind): StatementIr
    {
        $statement = $this->linked->statements[$id]->statement ?? throw new \RuntimeException("Missing statement '{$id}'");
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
        $ownerType = $this->linked->resultColumns[$owner->getId()]->type;
        // An owner-only predicate still needs its target for eviction, never for argument binding.
        $childMap = $ownerOnly ? null : $target?->map;
        $childType = $childMap !== null ? $this->linked->resultColumns[$childMap->getId()]->type : null;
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

        $write = $this->linked->statements[$id]->writeMap;
        $columns = $write->properties ?? [];
        $writeOwner = $this->linked->writeFor($statement->id, $owner) !== null;
        $writeChild = $childMap !== null && $this->linked->writeFor($statement->id, $childMap) !== null;
        $shared = $writeOwner && $writeChild;
        if ($shared) {
            $writeOwner = $statement->write->writeParam === $ownerParam;
            $writeChild = !$writeOwner && $statement->write->writeParam === $childParam;
        }

        $policy = GraphPolicyPlan::plan($this->linked, $owner, $statement, $this->queries[$id], relation: true, child: $childMap);
        $arguments = [];
        $needsChild = false;
        foreach ($statement->getParamOrder() as $param) {
            if (isset($policy->arguments[$param])) {
                $arguments[$param] = $policy->arguments[$param];
                continue;
            }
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
                } elseif (isset($columns[$param]) && $shared) {
                    throw new \RuntimeException("writeMap '{$write->map->getId()}' is ambiguous for statement '{$id}'");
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
            $relation, $target, $id, $this->linked->graph->dmlMethod($id), $arguments, $needsChild, $snapshot, $policy,
        );
    }
}
