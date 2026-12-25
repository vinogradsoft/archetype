<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\TransactionScope;

/**
 * @internal One mapper lookup cache per flush. A listener or rollback can invalidate it.
 * @phpstan-import-type GraphWrite from SharedSnapshotMap
 */
final class FlushExecutor
{
    /** @var array<string, WriteGraphMapper|null> */
    private array $mappers = [];

    public function __construct(private readonly WriteQueue $queue, private ?WriteCollections $collections = null) {}

    public function resetMappers(): void
    {
        $this->mappers = [];
    }

    /** @return int Number of explicit writes still requiring an identity check. */
    public function computeChangeSets(): int
    {
        $pending = $this->queue->pending;
        $unchecked = $pending->count();
        $managed = $this->queue->registry->getIdentityMap()->getAll();
        if ($managed === []) {
            return $unchecked;
        }

        // Keep explicit operations intact if a later mapper or snapshot reader fails.
        $incoming = $unchecked === 0 ? null : clone $pending;
        try {
            return $this->detectChanges($managed, $pending, $unchecked);
        } catch (\Throwable $error) {
            $this->queue->pending = $incoming ?? new PendingChanges();
            throw $error;
        }
    }

    /** @param array<string, object> $managed */
    private function detectChanges(array $managed, PendingChanges $pending, int $unchecked): int
    {
        $snapshots = $this->queue->registry->getSnapshotMap();
        foreach ($managed as $key => $entity) {
            $scheduled = $pending->scheduled($key);
            $mapper = $this->mapper($entity, required: $scheduled === $entity);
            if ($mapper === null) {
                if (!$snapshots->hasChangesWithoutMapper($key, $entity)) {
                    continue;
                }
                $mapper = $this->mapper($entity);
            }
            $idKey = IdentityKey::encode($mapper->extractId($entity));
            if ($idKey === null || $mapper->identityType($entity) . ':' . $idKey !== $key) {
                throw new \RuntimeException('Managed entity identifier changed for ' . $entity::class);
            }
            if ($scheduled !== null) {
                if ($scheduled === $entity) {
                    $unchecked--;
                }
                continue;
            }
            $diff = $snapshots->changedFields($key, $mapper, $entity);
            if ($diff !== []) {
                $this->queue->scheduleChanges($entity, $mapper, $key, $diff, automatic: true);
            }
        }
        if ($pending->detected !== [] && count($pending->dirtyObjects) > 1 && count($this->mappers) > 1) {
            $this->orderUpdates($pending);
        }
        return $unchecked;
    }

    /** Combine only the selected writers. Never enumerate an owner's live collection during detection. */
    private function orderUpdates(PendingChanges $pending): void
    {
        $owners = [];
        foreach ($this->mappers as $type => $mapper) {
            if ($mapper === null) {
                continue;
            }
            foreach ($mapper::OWNED_UPDATES[$type] ?? [] as $child) {
                if (isset($this->mappers[$child])) {
                    $owners[$child][$type] = true;
                }
            }
        }
        if ($owners === []) {
            return;
        }

        // Explicit requests retain their position. Only automatic updates can be covered by a cascade.
        $remaining = $pending->dirtyObjects;
        $ordered = [];
        do {
            $types = [];
            foreach ($remaining as $entity) {
                $types[$entity::class] = true;
            }
            $blocked = [];
            foreach ($types as $type => $_) {
                if (isset($owners[$type]) && array_intersect_key($owners[$type], $types) !== []) {
                    $blocked[$type] = true;
                }
            }
            if ($blocked === [] || count($blocked) === count($types)) {
                // Independent types and cycles have no further type-level order.
                $ordered += $remaining;
                break;
            }
            $later = [];
            foreach ($remaining as $key => $entity) {
                if (isset($pending->detected[$key], $blocked[$entity::class])) {
                    $later[$key] = $entity;
                } else {
                    $ordered[$key] = $entity;
                }
            }
            $remaining = $later;
        } while ($remaining !== []);
        $pending->dirtyObjects = $ordered;
    }

    public function validateScheduledIdentities(bool $managedChecked): void
    {
        $identity = $this->queue->registry->getIdentityMap();
        // Managed entities were just checked by computeChangeSets unless a listener could have changed them.
        $managed = $identity->getAll();
        foreach ([$this->queue->pending->newObjects, $this->queue->pending->dirtyObjects, $this->queue->pending->removedObjects] as $items) {
            foreach ($items as $key => $entity) {
                $same = ($managed[$key] ?? null) === $entity;
                if ($managedChecked && $same) {
                    continue;
                }
                $mapper = $this->mapper($entity);
                $id = WriteQueue::checkedId($mapper, $entity, $key);
                if (!$same) {
                    $identity->managedForWrite($mapper->identityType($entity), $id, $entity);
                }
            }
        }
        foreach ($this->queue->pending->orphanRemovalsByOwner as [$owner, , $key]) {
            $this->validateOrphanTarget($this->mapper($owner), $owner, $key);
        }
        foreach ($this->queue->pending->orphanRemovals as [$owner, , $children, $keys]) {
            $mapper = $this->mapper($owner);
            foreach ($children as $index => $child) {
                $this->validateOrphanTarget($mapper, $child, $keys[$index]);
            }
        }
    }

    private function validateOrphanTarget(WriteGraphMapper $mapper, object $target, ?string $key): void
    {
        if ($key !== IdentityKey::encode($mapper->extractId($target))) {
            throw new \RuntimeException('Scheduled orphan removal identifier changed for ' . $target::class);
        }
        $this->queue->registry->getIdentityMap()->managedForWrite($mapper->identityType($target), $key, $target);
    }

    public function validateWriteContexts(): void
    {
        $pending = $this->queue->pending;
        if ($pending->contexts !== []) {
            $collections = $this->collections();
            // Follow write order. Only an earlier full graph can replace an automatic update.
            // At execution the actual SQL effects still decide whether to skip that update.
            $covered = $pending->mayCoverDetectedUpdates() ? new \WeakMap() : null;
            foreach ([
                'insert' => $pending->newObjects,
                'update' => $pending->dirtyObjects,
                'delete' => $pending->removedObjects,
            ] as $operation => $entities) {
                foreach ($entities as $key => $entity) {
                    $write = $pending->contexts[$key] ?? null;
                    if ($write === null || isset($pending->detected[$key], $covered[$entity])) {
                        continue;
                    }
                    $this->contextual($entity)->validateWriteContext(
                        $write, $entity, $operation, $collections, $pending->dirtyFields[$key] ?? null, covered: $covered,
                    );
                }
            }
        }
        foreach ($pending->orphanRemovalsByOwner as [$owner, $relation, , $write]) {
            if ($write !== null) {
                $this->contextual($owner)->validateWriteContext(
                    $write, $owner, 'byOwner', $this->collections(), relation: $relation,
                );
            }
        }
        foreach ($pending->orphanRemovals as [$owner, $relation, $items, , $write]) {
            if ($write !== null) {
                $this->contextual($owner)->validateWriteContext(
                    $write, $owner, 'orphans', $this->collections(), relation: $relation, items: $items,
                );
            }
        }
    }

    /** Rollback invalidates mapper lookups and coverage, but replays the same collection membership. */
    private function collections(): WriteCollections
    {
        return $this->collections ??= $this->queue->collections();
    }

    private function contextual(object $entity): ContextualWriteGraphMapper
    {
        $mapper = $this->mapper($entity);
        return $mapper instanceof ContextualWriteGraphMapper
            ? $mapper : throw new \LogicException('Mapper no longer supports the scheduled write context.');
    }

    public function supportsSingleStatement(): bool
    {
        if ($this->queue->pending->count() !== 1) {
            return false;
        }

        $fields = null;
        if ($this->queue->pending->newObjects !== []) {
            $entity = reset($this->queue->pending->newObjects);
            $operation = FastPathWriteGraphMapper::OP_INSERT;
        } elseif ($this->queue->pending->dirtyObjects !== []) {
            $key = array_key_first($this->queue->pending->dirtyObjects);
            $entity = $this->queue->pending->dirtyObjects[$key];
            $operation = FastPathWriteGraphMapper::OP_UPDATE;
            $fields = $this->queue->pending->dirtyFields[$key] ?? null;
        } elseif ($this->queue->pending->removedObjects !== []) {
            $entity = reset($this->queue->pending->removedObjects);
            $operation = FastPathWriteGraphMapper::OP_DELETE;
        } else {
            return false;
        }

        $mapper = $this->mapper($entity);
        return $mapper instanceof FastPathWriteGraphMapper
            && $mapper->supportsSingleStatementFastPath($entity, $operation, $fields);
    }

    public function write(?TransactionScope $scope = null): void
    {
        // SQL callbacks can schedule the next batch. They must not mutate this one.
        $batch = $this->queue->take();
        try {
            if ($batch->mayCoverDetectedUpdates()) {
                $this->queue->registry->getSnapshotMap()->captureGraphWrites(
                    fn(\WeakMap $written) => $this->flushEntityWrites($batch, $scope, $written)
                );
            } else {
                $this->flushEntityWrites($batch, $scope);
            }
            foreach ($batch->orphanRemovalsByOwner as [$owner, $relation, $key, $write]) {
                $mapper = $this->mapper($owner);
                $this->validateOrphanTarget($mapper, $owner, $key);
                if ($mapper instanceof ContextualWriteGraphMapper) {
                    $mapper->removeOrphansByOwner($owner, $relation, $write, $this->collections);
                } else {
                    $mapper->removeOrphansByOwner($owner, $relation);
                }
                $scope?->assertCurrent();
            }
            foreach ($batch->orphanRemovals as [$owner, $relation, $items, $keys, $write]) {
                $mapper = $this->mapper($owner);
                foreach ($items as $index => $child) {
                    $this->validateOrphanTarget($mapper, $child, $keys[$index]);
                }
                if ($mapper instanceof ContextualWriteGraphMapper) {
                    $mapper->removeOrphans($owner, $relation, $items, $write, $this->collections);
                } else {
                    $mapper->removeOrphans($owner, $relation, $items);
                }
                $scope?->assertCurrent();
            }
            if ($batch->removedObjects !== []) {
                foreach ($this->queue->registry->sortForDelete($batch->removedObjects) as $key => $entity) {
                    $mapper = $this->scheduledMapper($entity, $key);
                    if ($mapper instanceof ContextualWriteGraphMapper) {
                        $mapper->deleteGraph($entity, $batch->contexts[$key], $this->collections);
                    } else {
                        $mapper->deleteGraph($entity);
                    }
                    $scope?->assertCurrent();
                }
            }
        } catch (\Throwable $failure) {
            $this->queue->pending = $batch;
            throw $failure;
        }
    }

    /** @param \WeakMap<object, GraphWrite>|null $written */
    private function flushEntityWrites(PendingChanges $batch, ?TransactionScope $scope, ?\WeakMap $written = null): void
    {
        if ($batch->newObjects !== []) {
            foreach ($this->queue->registry->sortForInsert($batch->newObjects) as $key => $entity) {
                $mapper = $this->scheduledMapper($entity, $key);
                if ($mapper instanceof ContextualWriteGraphMapper) {
                    $mapper->insertGraph($entity, $batch->contexts[$key], $this->collections);
                } else {
                    $mapper->insertGraph($entity);
                }
                $scope?->assertCurrent();
            }
        }
        foreach ($batch->dirtyObjects as $key => $entity) {
            $mapper = $this->mapper($entity);
            $id = WriteQueue::checkedId($mapper, $entity, $key);
            $fields = $batch->dirtyFields[$key] ?? null;
            if (isset($batch->detected[$key])) {
                // An opaque cascade can evict this instance. Its queued values could undo the SQL.
                $managed = $this->queue->registry->getIdentityMap()->get($mapper->identityType($entity), $id);
                if ($managed !== $entity) {
                    throw new \RuntimeException('Cannot auto-update an evicted entity. Reload ' . $entity::class);
                }
                if (isset($written[$entity]) && $written[$entity]['key'] === $id) {
                    $mask = $written[$entity]['fields'];
                    $remaining = $mask === null ? [] : array_diff_key($batch->detected[$key], $mask);
                    if ($remaining === []) {
                        continue;
                    }
                    if ($fields !== null) {
                        $selection = $mapper::CHANGE_MASKS[$entity::class] ?? null;
                        $fields = $selection === null ? $remaining : PendingChanges::omitCoveredGuards(
                            $this->queue->selectGuards($entity, $remaining, $selection), $selection['groups'],
                        );
                    }
                }
            }
            if ($fields !== null && isset($batch->dirtyFieldsExplicit[$key]) && !$mapper->supportsFieldUpdate($entity)) {
                throw new \RuntimeException('Mapper does not support updateFields for ' . $entity::class);
            }
            if ($mapper instanceof ContextualWriteGraphMapper) {
                $mapper->updateGraph($entity, $fields, $batch->contexts[$key], $this->collections);
            } else {
                $mapper->updateGraph($entity, $fields);
            }
            $scope?->assertCurrent();
        }
    }

    /** An earlier graph or SQL observer can change an object after batch validation. */
    private function scheduledMapper(object $entity, string $key): WriteGraphMapper
    {
        $mapper = $this->mapper($entity);
        WriteQueue::checkedId($mapper, $entity, $key);
        return $mapper;
    }

    /** @return ($required is true ? WriteGraphMapper : WriteGraphMapper|null) */
    private function mapper(object $entity, bool $required = true): ?WriteGraphMapper
    {
        return $this->mappers[$entity::class] ??= $this->queue->registry->getWriteMapper($entity::class, $required);
    }
}
