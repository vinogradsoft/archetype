<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Cache\L2CacheApi;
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
    /** @var array<string, WriteContext> */
    private array $contexts;
    public int $count;

    /** @param iterable<object> $entities */
    public function __construct(
        private WriteQueue $queue,
        iterable $entities,
        private bool $deleted,
    ) {
        $identity = $this->queue->registry->getIdentityMap();
        $items = $ids = $mappers = $contexts = [];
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
            $write = WriteQueue::captureContext($mapper);
            if ($write !== null) {
                $contexts[$key] = $write;
            }
            $items[$key] = $entity;
            $ids[$key] = $id;
        }
        $this->contexts = $contexts;
        $this->items = $items;
        $this->ids = $ids;
        $this->mappers = $mappers;
        $this->count = count($items);
        // Resuming an iterator can mutate any previously yielded object.
        if (!is_array($entities) && $items !== []) {
            $this->validate();
        }
    }

    /** @param callable(?WriteCollections):void $flush */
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
        // Later chunks must consume the same inputs we validate before the first chunk.
        $collections = null;
        foreach ($this->items as $key => $entity) {
            $id = $ids[$key];
            if ($id === null && !$deleted) {
                WriteQueue::requireInsertPolicy($mappers[$entity::class], $entity);
            }
            $write = $this->contexts[$key] ?? null;
            if ($capacity > 0 || ($incoming > 0 && $this->queue->pending->scheduled($key) !== null) || ($deleted && $id === null)) {
                WriteQueue::scheduleWrite($first, $entity, $key, $id, $deleted, $write);
                --$capacity;
            } else {
                $mapper = $mappers[$entity::class];
                if ($mapper instanceof ContextualWriteGraphMapper) {
                    $mapper->validateWriteContext(
                        $this->contexts[$key], $entity, $deleted ? 'delete' : ($id === null ? 'insert' : 'update'),
                        $collections ??= $this->queue->collections(),
                    );
                }
                $later[$key] = $entity;
            }
        }
        $this->queue->pending = $first;
        foreach ($later as $key => $entity) {
            if ($this->queue->pending->count() >= $flushEvery) {
                $flush($collections);
            }
            $id = WriteQueue::checkedId($mappers[$entity::class], $entity, $key);
            WriteQueue::scheduleWrite($this->queue->pending, $entity, $key, $id, $deleted, $this->contexts[$key] ?? null);
        }
        if ($this->queue->pending->count() > 0) {
            $flush($collections);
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
        // Only the caller knows the SQL in this callback. Its enclosing scope owns
        // the region evictions, even when no generated graph method is called.
        $writers = array_filter($this->mappers, static fn(WriteGraphMapper $mapper): bool =>
            $mapper instanceof L2CacheApi && $mapper->entityCacheRegions() !== []
        );
        $registered = $this->queue->registry->getEntityCaches();
        $cacheable = $writers !== [] || ($registered !== null && array_any(
            $this->items,
            fn(object $item): bool => $registered->regionMappers($this->mappers[$item::class]->identityType($item)) !== [],
        ));
        $hooks = $cacheable ? TransactionScope::activeHooks($scope->executor) : null;
        // Commit hooks from a previous flush may already have scheduled work.
        $this->queue->pending = clone $this->queue->pending;
        $input = array_values($this->items);
        $written = $this->queue->registry->getSnapshotMap()->captureGraphWrites(
            static fn() => $operation($input)
        );
        $scope->assertCurrent();
        $ids = $this->validate(allowAssignedIds: !$this->deleted);
        $regions = $this->syncBulkState($ids, $written, $writers);
        foreach ($regions as $type => $targets) {
            if ($targets === []) {
                continue;
            }
            $evict = static function () use ($targets, $type): void {
                foreach ($targets as $mapper) {
                    $mapper->evictEntityRegion($type);
                }
            };
            if ($hooks !== null) {
                $hooks->addAfterCommitCallback($evict, synchronize: true);
            } else {
                $evict();
            }
        }
    }

    /**
     * @param array<string, ?string> $ids
     * @param \WeakMap<object, GraphWrite> $written
     * @param array<string, L2CacheApi> $writers
     * @return array<string, array<int, L2CacheApi>> Regions for types with writes outside the graph.
     */
    private function syncBulkState(array $ids, \WeakMap $written, array $writers): array
    {
        $deleted = $this->deleted;
        $mappers = $this->mappers;
        $identity = $this->queue->registry->getIdentityMap();
        $snapshots = $this->queue->registry->getSnapshotMap();
        $registered = $this->queue->registry->getEntityCaches();
        $regions = [];
        foreach ($this->items as $original => $entity) {
            $key = $ids[$original];
            // A graph owns the identity, snapshot and L2 effects even when
            // the operation recorded an empty mask (e.g. DO NOTHING).
            if (!$deleted && $key !== null && ($written[$entity]['key'] ?? null) === $key) {
                continue;
            }
            $mapper = $mappers[$entity::class];
            $type = $mapper->identityType($entity);
            $regions[$type] ??= $registered?->regionMappers($type) ?? [];
            // Application mappers may expose L2 without registering in SessionContext.
            if (isset($writers[$entity::class])) {
                $regions[$type][spl_object_id($mapper)] = $writers[$entity::class];
            }
            if ($key !== null) {
                $managed = $identity->get($type, $key);
                if ($managed !== null && ($deleted || $managed !== $entity)) {
                    $identity->remove($type, $key);
                }
                if ($deleted && $snapshots->get($type, $key) !== null) {
                    $snapshots->remove($type, $key);
                } elseif (!$deleted) {
                    $snapshot = $mapper->snapshotEntity($entity);
                    if ($snapshots->get($type, $key) !== $snapshot) {
                        $snapshots->put($type, $key, $snapshot);
                    }
                }
            }
        }

        return $regions;
    }
}
