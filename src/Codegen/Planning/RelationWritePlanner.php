<?php
declare(strict_types=1);

namespace Archetype\Codegen\Planning;

use Archetype\Codegen\Analysis\WriteGraph;
use Archetype\Codegen\Ir\MapperIr;
use Archetype\Codegen\Ir\RelationMapIr;
use Archetype\Codegen\Ir\ResultMapIr;
use Archetype\Codegen\Ir\StatementIr;

/** @internal Bind parameters before deciding whether a relation write needs to read the child objects. */
final readonly class RelationWritePlanner
{
    public function __construct(private MapperIr $mapper, private WriteGraph $graph) {}

    /** @param array<string, UpdateFieldPlan> $fields */
    public function plan(ResultMapIr $owner, array $fields): RelationWritePlan
    {
        $id = $owner->getId();
        $deletes = $owner->getDeleteIds() !== [];
        $links = $detach = $orphans = $masks = [];
        $reads = $changes = [];
        foreach ([...$owner->getAssociations(), ...$owner->getCollections()] as $relation) {
            if ($relation->getOwnership() !== RelationMapIr::OWNERSHIP_LINK) {
                continue;
            }
            $target = $this->mapper->relationTarget($relation);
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
        if ($deletes) {
            foreach ($owned['detach'] as $relation) {
                if ($relation->getDetachBatchId() === null && ($remove = $relation->getDetachId()) !== null) {
                    $detach[$relation->getProperty()] = $this->step(
                        $owner, $relation, $this->mapper->relationTarget($relation), $remove,
                    );
                }
            }
        }
        foreach ($this->graph->orphanOwners[$id] ?? [] as $relation) {
            $orphans[] = $this->step(
                $owner, $relation, null, (string)$relation->getOrphanRemovalByOwnerId(), StatementIr::KIND_DELETE,
            );
        }
        foreach ([...$owned['update_before'], ...$owned['update_after']] as $relation) {
            if (($batch = $relation->getUpdateBatchId()) === null) {
                continue;
            }
            $target = $this->mapper->relationTarget($relation)
                ?? throw new \LogicException("Missing target for owned relation '{$relation->getProperty()}'");
            $masks[$relation->getProperty()] = OwnedBatchPlanner::updateMask(
                $this->statement($batch, StatementIr::KIND_UPDATE), $target, $fields[$target->getId()],
            );
        }
        return new RelationWritePlan($links, [...$reads, ...$changes], $detach, $orphans, $masks);
    }

    private function statement(string $id, ?string $kind): StatementIr
    {
        $statement = $this->mapper->getStatement($id) ?? throw new \RuntimeException("Missing statement '{$id}'");
        if ($kind !== null && $statement->getKind() !== $kind) {
            throw new \RuntimeException("Statement '{$id}' must be <{$kind}>");
        }
        if ($kind === null && !in_array($statement->getKind(), [StatementIr::KIND_UPDATE, StatementIr::KIND_DELETE], true)) {
            throw new \RuntimeException("Detach statement '{$id}' must be <update> or <delete>");
        }
        return $statement;
    }

    private function step(
        ResultMapIr $owner,
        RelationMapIr $relation,
        ?ResultMapIr $target,
        string $id,
        ?string $kind = null,
    ): RelationWriteStep {
        $statement = $this->statement($id, $kind);
        $signature = $statement->getMethodSignature()
            ?? throw new \RuntimeException("CRUD graph requires interface method for statement '{$id}'");
        $ownerType = ltrim($owner->getType(), '\\');
        $childType = $target !== null ? ltrim($target->getType(), '\\') : null;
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

        $writeId = $statement->getWriteMapId();
        $write = $writeId !== null ? $this->mapper->getWriteMap($writeId) : null;
        $columns = WriteMapColumnPlanner::properties($this->mapper, $write);
        $writeType = $write === null ? null : ltrim($write->getType(), '\\');
        $writeOwner = $writeType === $ownerType;
        $writeChild = $writeType !== null && $writeType === $childType;
        if ($writeOwner && $writeChild) {
            $writeOwner = $statement->getWriteParam() === $ownerParam;
            $writeChild = !$writeOwner && $statement->getWriteParam() === $childParam;
        }

        $arguments = [];
        $needsChild = false;
        foreach ($statement->getParamOrder() as $param) {
            $property = null;
            if ($param === $ownerParam || $param === $childParam) {
                $child = $param === $childParam;
            } else {
                $onOwner = $owner->findField($param) !== null;
                $onChild = $target?->findField($param) !== null;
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
        return new RelationWriteStep(
            $relation, $target, $id, $this->graph->dmlMethod($id), $arguments, $needsChild,
        );
    }
}
