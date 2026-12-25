<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionScope;
use Archetype\Event\EntityEventArgs;
use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;
use Archetype\Util\Identifier;

class UnitOfWork implements ChangeTracker
{
    private readonly WriteQueue $queue;
    private readonly WriteTransactions $transactions;
    private bool $autoDetectChanges = true;
    private bool $flushing = false;

    public function __construct(
        private readonly MapperRegistry $mapperRegistry,
        private readonly TransactionExecutor $transactionExecutor,
        ?RetryPolicy $retryPolicy = null,
        private ?EventManager $eventManager = null,
    ) {
        $this->queue = new WriteQueue($mapperRegistry);
        $this->transactions = new WriteTransactions($this->queue, $transactionExecutor, $retryPolicy);
    }

    public function setAutoDetectChanges(bool $enabled): void
    {
        $this->autoDetectChanges = $enabled;
    }

    public function setRetryPolicy(?RetryPolicy $retryPolicy): void
    {
        $this->transactions->retryPolicy = $retryPolicy;
    }

    public function setEventManager(?EventManager $eventManager): void
    {
        $this->eventManager = $eventManager;
    }

    public function getEventManager(): ?EventManager
    {
        return $this->eventManager;
    }

    /** @return array{lastFlushRetries:int,totalRetries:int} */
    public function retryStats(): array
    {
        return $this->transactions->retryStats();
    }

    public function resetRetryStats(): void
    {
        $this->transactions->resetRetryStats();
    }

    #[\Override]
    public function pendingCount(): int
    {
        return $this->queue->pending->count();
    }

    public function flushEvery(int $batchSize, ?FlushOptions $options = null): bool
    {
        $this->assertPositiveInt($batchSize, 'batchSize');
        if ($this->pendingCount() < $batchSize) {
            return false;
        }
        $this->flush($options);
        return true;
    }

    public function flushPending(?FlushOptions $options = null): bool
    {
        return $this->flushEvery(1, $options);
    }

    /**
     * @param iterable<object> $entities
     * @param callable(array<object>):mixed|null $bulkOperation
     */
    public function persistAll(
        iterable $entities,
        ?callable $bulkOperation = null,
        int $bulkThreshold = 50,
        int $flushEvery = 100,
        ?FlushOptions $flushOptions = null
    ): int
    {
        return $this->writeAll($entities, $bulkOperation, $bulkThreshold, $flushEvery, $flushOptions, deleted: false);
    }

    /**
     * @param iterable<object> $entities
     * @param callable(array<object>):mixed|null $bulkOperation
     */
    public function removeAll(
        iterable $entities,
        ?callable $bulkOperation = null,
        int $bulkThreshold = 50,
        int $flushEvery = 100,
        ?FlushOptions $flushOptions = null
    ): int
    {
        return $this->writeAll($entities, $bulkOperation, $bulkThreshold, $flushEvery, $flushOptions, deleted: true);
    }

    /**
     * @param iterable<object> $entities
     * @param callable(array<object>):mixed|null $bulkOperation
     */
    private function writeAll(
        iterable $entities,
        ?callable $bulkOperation,
        int $bulkThreshold,
        int $flushEvery,
        ?FlushOptions $options,
        bool $deleted,
    ): int {
        $this->assertCanFlush();
        $this->assertPositiveInt($bulkThreshold, 'bulkThreshold');
        $this->assertPositiveInt($flushEvery, 'flushEvery');
        $batch = new WriteBatch($this->queue, $entities, $deleted);
        if ($batch->count === 0) {
            return 0;
        }

        // A global identity scan here would write later batches ahead of schedule.
        $options ??= FlushOptions::perFlush();
        if ($bulkOperation === null || $batch->count < $bulkThreshold) {
            $batch->schedule($flushEvery, fn(?WriteCollections $collections) => $this->flushBatch(
                $options, detectChanges: false, collections: $collections,
            ));
            return $batch->count;
        }

        if ($this->pendingCount() > 0) {
            $this->flushBatch($options, detectChanges: false);
        }
        $batch->validate();
        $this->flushing = true;
        try {
            $this->transactions->bulk($options, static fn(TransactionScope $scope) => $batch->execute($scope, $bulkOperation));
        } finally {
            $this->flushing = false;
        }
        return $batch->count;
    }

    public function snapshot(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $key = IdentityKey::encode($mapper->extractId($entity))
            ?? throw new \RuntimeException('Cannot take a snapshot of ' . $entity::class . ' without an ID.');
        $type = $mapper->identityType($entity);
        $managed = $this->mapperRegistry->getIdentityMap()->managedForWrite($type, $key, $entity);
        if ($managed !== null && $managed !== $entity) {
            throw new \RuntimeException('Cannot take a snapshot of a different instance of ' . $entity::class);
        }
        $this->mapperRegistry->getSnapshotMap()->setBaseline($type, $key, $entity, $mapper->snapshotEntity($entity));
    }

    /**
     * @param object $entity
     * @param list<string>|array<string, bool>|null $fields
     * @return void
     */
    #[\Override]
    public function markDirty(object $entity, ?array $fields = null): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity))
            ?? throw new \RuntimeException('Cannot mark ' . $entity::class . ' dirty without an ID.');
        $key = WriteQueue::entityKey($mapper, $entity, $idKey);

        if ($fields !== null) {
            $normalized = $this->normalizeDirtyFields($fields);
            if ($normalized === []) {
                return;
            }
            $allowlist = $mapper->updateFieldsAllowlist($entity);
            if ($allowlist !== null) {
                $unknown = array_diff_key($normalized, $allowlist);
                if ($unknown !== []) {
                    $class = $entity::class;
                    $names = implode(', ', array_keys($unknown));
                    throw new \RuntimeException("Unknown update fields for {$class}: {$names}");
                }
            }
            $this->queue->pending->queueUpdate($entity, $key, WriteQueue::captureContext($mapper), $normalized, explicit: true);
            return;
        }

        $diff = $this->mapperRegistry->getSnapshotMap()->changedFields($key, $mapper, $entity);
        if ($diff !== []) {
            $this->queue->scheduleChanges($entity, $mapper, $key, $diff);
        }
    }

    /** Schedule an insert, including when the application has already assigned the ID. */
    #[\Override]
    public function add(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity));
        $this->queue->pending->queueInsert(
            $entity, WriteQueue::entityKey($mapper, $entity, $idKey), WriteQueue::captureContext($mapper),
        );
    }

    /** Schedule a full update, or an insert if the mapping allows it for a missing ID. */
    #[\Override]
    public function persist(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity));
        $key = WriteQueue::entityKey($mapper, $entity, $idKey);
        if ($idKey === null) {
            WriteQueue::requireInsertPolicy($mapper, $entity);
        }
        WriteQueue::scheduleWrite($this->queue->pending, $entity, $key, $idKey, false, WriteQueue::captureContext($mapper));
    }

    /** Cancel a pending insert for this instance or schedule a delete. */
    #[\Override]
    public function remove(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity));
        $this->queue->pending->queueRemoval(
            $entity, WriteQueue::entityKey($mapper, $entity, $idKey), $idKey, WriteQueue::captureContext($mapper),
        );
    }

    /**
     * @param object $entity
     * @return void
     */
    public function attach(object $entity): void
    {
        $mapper = $this->mapperRegistry->getMapper($entity::class);
        if ($mapper instanceof AttachMergeMapper) {
            $mapper->attach($entity);
            return;
        }
        $class = $entity::class;
        throw new \RuntimeException("Mapper must implement AttachMergeMapper for attach: {$class}");
    }

    /**
     * @param object $entity
     * @return object
     */
    public function merge(object $entity): object
    {
        $mapper = $this->mapperRegistry->getMapper($entity::class);
        if ($mapper instanceof AttachMergeMapper) {
            return $mapper->merge($entity);
        }
        $class = $entity::class;
        throw new \RuntimeException("Mapper must implement AttachMergeMapper for merge: {$class}");
    }

    /**
     * @param object $owner
     * @param string $relation
     * @param iterable<object> $items
     * @return void
     */
    #[\Override]
    public function removeOrphans(object $owner, string $relation, iterable $items): void
    {
        if (!Identifier::isValid($relation)) {
            throw new \RuntimeException("Invalid relation name: {$relation}");
        }
        $mapper = $this->mapperRegistry->getWriteMapper($owner::class);
        $children = $keys = [];
        foreach (WriteQueue::objects($items, 'removeOrphans') as $child) {
            $children[] = $child;
            $keys[] = IdentityKey::encode($mapper->extractId($child));
        }
        $this->queue->pending->orphanRemovals[] = [$owner, $relation, $children, $keys, WriteQueue::captureContext($mapper)];
    }

    /**
     * @param object $owner
     * @param string $relation
     * @return void
     */
    #[\Override]
    public function removeOrphansByOwner(object $owner, string $relation): void
    {
        if (!Identifier::isValid($relation)) {
            throw new \RuntimeException("Invalid relation name: {$relation}");
        }
        $mapper = $this->mapperRegistry->getWriteMapper($owner::class);
        $this->queue->pending->orphanRemovalsByOwner[] = [
            $owner, $relation, IdentityKey::encode($mapper->extractId($owner)), WriteQueue::captureContext($mapper),
        ];
    }

    /**
     * @return void
     * @throws \Exception
     */
    public function flush(?FlushOptions $options = null): void
    {
        $this->flushBatch($options ?? FlushOptions::perFlush(), $this->autoDetectChanges);
    }

    private function assertCanFlush(): void
    {
        if ($this->flushing) {
            throw new \LogicException('Cannot call flush() while a flush is in progress.');
        }
    }

    private function flushBatch(FlushOptions $options, bool $detectChanges, ?WriteCollections $collections = null): void
    {
        $this->assertCanFlush();
        $this->flushing = true;
        $flush = new FlushExecutor($this->queue, $collections);
        try {
            $this->transactions->beginFlush();

            $unchecked = $detectChanges ? $flush->computeChangeSets() : $this->pendingCount();

            $events = null;
            if ($this->eventManager !== null) {
                $scope = new TransactionScope($this->transactionExecutor);
                $this->dispatchFlushEvent(Events::PRE_FLUSH, $options, $this->queue->pending);
                $this->dispatchFlushEvent(Events::ON_FLUSH, $options, $this->queue->pending);
                // Freeze event membership and field masks before entity listeners can mutate the queue.
                $events = clone $this->queue->pending;
                $this->dispatchEntityEvents($events, before: true);
                $scope->assertCurrent();
                // Listeners may have switched the stores bound to a shared mapper.
                $flush->resetMappers();
            }
            if ($events !== null || $unchecked > 0) {
                $flush->validateScheduledIdentities($events === null && $detectChanges);
            }

            $flush->validateWriteContexts();
            $this->transactions->flush($options, $flush);

            if ($events !== null) {
                $this->dispatchEntityEvents($events, before: false);
                $this->dispatchFlushEvent(Events::POST_FLUSH, $options, $events);
            }
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * @param callable(self):mixed $operation
     */
    public function transactional(callable $operation, ?FlushOptions $flushOptions = null): mixed
    {
        $this->assertCanFlush();
        return $this->transactions->transactional(function (TransactionScope $scope) use ($operation, $flushOptions): mixed {
            $result = $operation($this);
            $scope->assertCurrent();
            $this->flush($flushOptions ?? FlushOptions::joinExisting());
            return $result;
        });
    }

    public function clear(): void
    {
        $this->queue->pending = new PendingChanges();
    }

    /**
     * Clear all managed session state: pending UoW work + shared identity map + shared snapshot map.
     *
     * Use this to reset a long-lived session without recreating the UnitOfWork.
     * Unlike clear(), this also resets the shared identity and snapshot stores.
     */
    public function clearManagedState(): void
    {
        $this->clear();
        $this->mapperRegistry->getIdentityMap()->clear();
        $this->mapperRegistry->getSnapshotMap()->clear();
    }

    private function dispatchEntityEvents(PendingChanges $state, bool $before): void
    {
        if ($this->eventManager === null) {
            return;
        }
        foreach ($state->newObjects as $entity) {
            $this->dispatchEntityEvent($before ? Events::PRE_INSERT : Events::POST_INSERT, $entity, null);
        }
        foreach ($state->dirtyObjects as $key => $entity) {
            $this->dispatchEntityEvent(
                $before ? Events::PRE_UPDATE : Events::POST_UPDATE,
                $entity,
                $state->dirtyFields[$key] ?? null
            );
        }
        foreach ($state->removedObjects as $entity) {
            $this->dispatchEntityEvent($before ? Events::PRE_REMOVE : Events::POST_REMOVE, $entity, null);
        }
    }

    private function dispatchFlushEvent(string $eventName, FlushOptions $options, PendingChanges $state): void
    {
        $eventManager = $this->eventManager;
        if ($eventManager === null || !$eventManager->shouldDispatch($eventName)) {
            return;
        }

        $eventManager->dispatchEvent(
            $eventName,
            new FlushEventArgs(
                $this,
                $options,
                count($state->newObjects),
                count($state->dirtyObjects),
                count($state->removedObjects),
                count($state->orphanRemovals) + count($state->orphanRemovalsByOwner)
            )
        );
    }

    /**
     * @param array<string, bool>|null $fields
     */
    private function dispatchEntityEvent(string $eventName, object $entity, ?array $fields): void
    {
        $eventManager = $this->eventManager;
        if ($eventManager === null || !$eventManager->shouldDispatch($eventName)) {
            return;
        }

        $eventManager->dispatchEvent($eventName, new EntityEventArgs($this, $entity, $fields));
    }

    /**
     * @param array<array-key, mixed> $fields
     * @return array<string, true>
     */
    private function normalizeDirtyFields(array $fields): array
    {
        $out = [];
        foreach ($fields as $key => $value) {
            if (is_string($value)) {
                $field = $value;
            } elseif (is_string($key) && $value === true) {
                $field = $key;
            } elseif (is_string($key) && $value === false) {
                continue;
            } else {
                $field = null;
            }
            if ($field === null || !Identifier::isValid($field)) {
                $label = is_string($value) ? $value : (is_string($key) ? $key : '');
                throw new \RuntimeException("Invalid dirty field name: {$label}");
            }
            $out[$field] = true;
        }
        return $out;
    }

    private function assertPositiveInt(int $value, string $label): void
    {
        if ($value < 1) {
            throw new \InvalidArgumentException("{$label} must be >= 1");
        }
    }
}
