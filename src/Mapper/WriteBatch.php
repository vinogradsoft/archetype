<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Cache\L2CacheApi;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;

/**
 * @internal Resolve a whole batch before the first write, then recheck IDs at each boundary.
 * @phpstan-import-type GraphWrite from SharedSnapshotMap
 */
final readonly class WriteBatch
{
    /** @var array<string, object> */
    private array $items;
    /** @var array<string, ?string> */
    private array $ids;
    /** @var array<string, WriteGraphMapper> */
    private array $mappers;
    public int $count;

    /** @param iterable<object> $entities */
    public function __construct(
        private WriteQueue $queue,
        iterable $entities,
        private bool $deleted,
    ) {
        $identity = $this->queue->registry->getIdentityMap();
        $items = $ids = $mappers = [];
        foreach (WriteQueue::objects($entities, $deleted ? 'removeAll' : 'persistAll') as $entity) {
            $mapper = $mappers[$entity::class] ??= $this->queue->registry->getWriteMapper($entity::class);
            $id = IdentityKey::encode($mapper->extractId($entity));
            $key = WriteQueue::entityKey($mapper, $entity, $id);
            if (isset($items[$key])) {
                PendingChanges::assertSameInstance($items[$key], $entity);
                continue;
            }
            if (($identity->getAll()[$key] ?? null) !== $entity) {
                $identity->managedForWrite($mapper->identityType($entity), $id, $entity);
            }
            $items[$key] = $entity;
            $ids[$key] = $id;
        }
        $this->items = $items;
        $this->ids = $ids;
        $this->mappers = $mappers;
        $this->count = count($items);
        // Resuming an iterator can mutate any previously yielded object.
        if (!is_array($entities) && $items !== []) {
            $this->validate();
        }
    }

    /** @param callable():void $flush */
    public function schedule(int $flushEvery, callable $flush): void
    {
        $deleted = $this->deleted;
        $mappers = $this->mappers;
        $ids = $this->ids;
        // Resolve conflicts and cancellations against the entire incoming queue.
        // No SQL or queue mutation may escape a failed preflight.
        $first = clone $this->queue->pending;
        $incoming = $this->queue->pending->count();
        $capacity = $flushEvery - $incoming;
        $later = [];
        foreach ($this->items as $key => $entity) {
            $id = $ids[$key];
            if ($id === null && !$deleted) {
                WriteQueue::requireInsertPolicy($mappers[$entity::class], $entity);
            }
            if ($capacity > 0 || ($incoming > 0 && $this->queue->pending->scheduled($key) !== null) || ($deleted && $id === null)) {
                WriteQueue::scheduleWrite($first, $entity, $key, $id, $deleted);
                --$capacity;
            } else {
                $later[$key] = $entity;
            }
        }
        $this->queue->pending = $first;
        foreach ($later as $key => $entity) {
            if ($this->queue->pending->count() >= $flushEvery) {
                $flush();
            }
            $id = WriteQueue::checkedId($mappers[$entity::class], $entity, $key);
            WriteQueue::scheduleWrite($this->queue->pending, $entity, $key, $id, $deleted);
        }
        if ($this->queue->pending->count() > 0) {
            $flush();
        }
    }

    /** @return array<string, ?string> */
    public function validate(bool $allowAssignedIds = false): array
    {
        $items = $this->items;
        $mappers = $this->mappers;
        $identity = $this->queue->registry->getIdentityMap();
        $ids = $assigned = [];
        foreach ($items as $key => $entity) {
            $mapper = $mappers[$entity::class];
            $new = $allowAssignedIds && $key === WriteQueue::entityKey($mapper, $entity, null);
            $id = WriteQueue::checkedId($mapper, $entity, $new ? null : $key);
            $identity->managedForWrite($mapper->identityType($entity), $id, $entity);
            if ($new && $id !== null) {
                $target = WriteQueue::entityKey($mapper, $entity, $id);
                PendingChanges::assertSameInstance($items[$target] ?? $assigned[$target] ?? null, $entity);
                $assigned[$target] = $entity;
            }
            $ids[$key] = $id;
        }
        return $ids;
    }

    /** @param callable(array<object>):mixed $operation */
    public function execute(TransactionScope $scope, callable $operation): void
    {
        // Commit hooks from a previous flush may already have scheduled work.
        $this->queue->pending = clone $this->queue->pending;
        $input = array_values($this->items);
        $written = $this->queue->registry->getSnapshotMap()->captureGraphWrites(
            static fn() => $operation($input)
        );
        $scope->assertCurrent();
        $ids = $this->validate(allowAssignedIds: !$this->deleted);
        $this->syncBulkState($scope, $ids, $written);
    }

    /**
     * @param array<string, ?string> $ids
     * @param \WeakMap<object, GraphWrite> $written
     */
    private function syncBulkState(TransactionScope $scope, array $ids, \WeakMap $written): void
    {
        $deleted = $this->deleted;
        $mappers = $this->mappers;
        $identity = $this->queue->registry->getIdentityMap();
        $snapshots = $this->queue->registry->getSnapshotMap();
        $regions = [];
        foreach ($this->items as $original => $entity) {
            $mapper = $mappers[$entity::class];
            $type = $mapper->identityType($entity);
            $key = $ids[$original];
            if ($key !== null) {
                // A graph operation in the callback may already own the change on
                // a participant. Do not journal it again on the coordinator.
                $managed = $identity->get($type, $key);
                if ($managed !== null && ($deleted || $managed !== $entity)) {
                    $identity->remove($type, $key);
                }
                if ($deleted && $snapshots->get($type, $key) !== null) {
                    $snapshots->remove($type, $key);
                } elseif (!$deleted && ($written[$entity]['key'] ?? null) !== $key) {
                    $snapshot = $mapper->snapshotEntity($entity);
                    if ($snapshots->get($type, $key) !== $snapshot) {
                        $snapshots->put($type, $key, $snapshot);
                    }
                }
            }
            if ($mapper instanceof L2CacheApi) {
                $regions[$type] = $mapper;
            }
        }

        // A custom bulk callback has no generated graph hooks or column-keyed IDs.
        $tx = $scope->executor;
        foreach ($regions as $type => $mapper) {
            $evict = static fn() => $mapper->evictEntityRegion($type);
            if ($tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
                $tx->addAfterCommitCallback($evict, synchronize: true);
            } else {
                $evict();
            }
        }
    }
}
