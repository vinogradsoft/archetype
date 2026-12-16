<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Cache\L2CacheApi;
use Archetype\Database\AfterCommitException;
use Archetype\Database\AfterRollbackException;
use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;
use Archetype\Event\EntityEventArgs;
use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;

/** @phpstan-import-type GraphWrite from SharedSnapshotMap */
class UnitOfWork
{
    private PendingChanges $pending;
    protected MapperRegistry $mapperRegistry;
    protected TransactionExecutor $transactionExecutor;
    private ?RetryPolicy $retryPolicy = null;
    private ?EventManager $eventManager = null;
    private bool $autoDetectChanges = true;
    /** @var array<string, WriteGraphMapper|null>|null Populated only during a single flush. */
    private ?array $flushMappers = null;
    private int $lastFlushRetries = 0;
    private int $totalRetries = 0;

    /**
     * @param MapperRegistry $mapperRegistry
     * @param TransactionExecutor $transactionExecutor
     */
    public function __construct(
        MapperRegistry      $mapperRegistry,
        TransactionExecutor $transactionExecutor,
        ?RetryPolicy $retryPolicy = null,
        ?EventManager $eventManager = null
    )
    {
        $this->pending = new PendingChanges();
        $this->mapperRegistry = $mapperRegistry;
        $this->transactionExecutor = $transactionExecutor;
        // Safe default: one immediate retry for deadlock/serialization failures.
        $this->retryPolicy = $retryPolicy ?? RetryPolicy::forDeadlocks(
            maxRetries: 1,
            baseDelayMs: 0,
            maxDelayMs: 0,
            jitter: 0.0
        );
        $this->eventManager = $eventManager;
    }

    public function setAutoDetectChanges(bool $enabled): void
    {
        $this->autoDetectChanges = $enabled;
    }

    public function setRetryPolicy(?RetryPolicy $retryPolicy): void
    {
        $this->retryPolicy = $retryPolicy;
    }

    public function setEventManager(?EventManager $eventManager): void
    {
        $this->eventManager = $eventManager;
    }

    public function getEventManager(): ?EventManager
    {
        return $this->eventManager;
    }

    /**
     * @return array{lastFlushRetries:int,totalRetries:int}
     */
    public function retryStats(): array
    {
        return [
            'lastFlushRetries' => $this->lastFlushRetries,
            'totalRetries' => $this->totalRetries,
        ];
    }

    public function resetRetryStats(): void
    {
        $this->lastFlushRetries = 0;
        $this->totalRetries = 0;
    }

    /**
     */
    public function pendingCount(): int
    {
        return count($this->pending->newObjects)
            + count($this->pending->dirtyObjects)
            + count($this->pending->removedObjects)
            + count($this->pending->orphanRemovals)
            + count($this->pending->orphanRemovalsByOwner);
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
        $identity = $this->mapperRegistry->getIdentityMap();
        $items = $ids = $mappers = [];
        foreach ($this->objects($entities, $deleted ? 'removeAll' : 'persistAll') as $entity) {
            $mapper = $mappers[$entity::class] ??= $this->mapperRegistry->getWriteMapper($entity::class);
            $id = IdentityKey::encode($mapper->extractId($entity));
            $key = $this->entityKey($mapper, $entity, $id);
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
        if ($items === []) {
            return 0;
        }

        $count = count($items);
        // Resuming an iterator can mutate any previously yielded object.
        if (!is_array($entities)) {
            $this->validateBatch($items, $mappers);
        }
        // A global identity scan here would write later batches ahead of schedule.
        $options ??= FlushOptions::perFlush();
        if ($bulkOperation !== null && $count >= $bulkThreshold) {
            if ($this->pendingCount() > 0) {
                $this->flushBatch($options, detectChanges: false);
            }
            $this->validateBatch($items, $mappers);
            $this->executeBulk($items, $mappers, $bulkOperation, $options, $deleted);
            return $count;
        }

        // Resolve conflicts and cancellations against the entire incoming queue.
        // No SQL or queue mutation may escape a failed preflight.
        $first = clone $this->pending;
        $incoming = $this->pendingCount();
        $capacity = $flushEvery - $incoming;
        $later = [];
        foreach ($items as $key => $entity) {
            $id = $ids[$key];
            if ($id === null && !$deleted) {
                $this->requireInsertPolicy($mappers[$entity::class], $entity);
            }
            if ($capacity > 0 || ($incoming > 0 && $this->pending->scheduled($key) !== null) || ($deleted && $id === null)) {
                $this->scheduleWrite($first, $entity, $key, $id, $deleted);
                --$capacity;
            } else {
                $later[$key] = $entity;
            }
        }
        $this->pending = $first;
        foreach ($later as $key => $entity) {
            if ($this->pendingCount() >= $flushEvery) {
                $this->flushBatch($options, detectChanges: false);
            }
            $id = $this->checkedId($mappers[$entity::class], $entity, $key);
            $this->scheduleWrite($this->pending, $entity, $key, $id, $deleted);
        }
        if ($this->pendingCount() > 0) {
            $this->flushBatch($options, detectChanges: false);
        }
        return $count;
    }

    /**
     * @param object $entity
     * @return void
     */
    public function add(object $entity): void
    {
        $this->insert($entity);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function persist(object $entity): void
    {
        $this->update($entity);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function snapshot(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $key = IdentityKey::encode($mapper->extractId($entity)) ?? throw new \RuntimeException('Id not null.');
        $type = $mapper->identityType($entity);
        $managed = $this->mapperRegistry->getIdentityMap()->managedForWrite($type, $key, $entity);
        if ($managed !== null && $managed !== $entity) {
            throw new \RuntimeException('Cannot take a snapshot of a different instance of ' . $entity::class);
        }
        $this->mapperRegistry->getSnapshotMap()->put($type, $key, $mapper->snapshotEntity($entity));
    }

    /**
     * @param object $entity
     * @param list<string>|array<string, bool>|null $fields
     * @return void
     */
    public function markDirty(object $entity, ?array $fields = null): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity)) ?? throw new \RuntimeException('Id not null.');
        $key = $this->entityKey($mapper, $entity, $idKey);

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
            $this->pending->queueUpdate($entity, $key, $normalized, explicit: true);
            return;
        }

        $this->detectChanges($entity, $mapper, $idKey, $key);
    }

    private function detectChanges(
        object $entity,
        WriteGraphMapper $mapper,
        string $idKey,
        string $key,
        bool $automatic = false
    ): void {
        $fields = null;
        $snapshot = $this->mapperRegistry->getSnapshotMap()->get($mapper->identityType($entity), $idKey);
        if ($snapshot !== null) {
            $current = $mapper->snapshotEntity($entity);
            if ($current === $snapshot) {
                return;
            }
            $diff = $this->diffSnapshotFields($snapshot, $current);
            $allowlist = $mapper->updateFieldsAllowlist($entity);
            if ($allowlist !== null) {
                $diff = array_intersect_key($diff, $allowlist);
            }
            if ($diff === []) {
                return;
            }
            if ($mapper->supportsFieldUpdate($entity)) {
                $fields = $diff;
            }
        }

        $this->pending->queueUpdate($entity, $key, $fields);
        if ($automatic && $snapshot !== null) {
            $this->pending->detected[$key] = $diff;
        }
    }

    /**
     * @param object $entity
     * @return void
     */
    public function insert(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity));
        $this->pending->queueInsert($entity, $this->entityKey($mapper, $entity, $idKey));
    }

    /**
     * @param object $entity
     * @return void
     */
    public function update(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity));
        $key = $this->entityKey($mapper, $entity, $idKey);
        if ($idKey === null) {
            $this->requireInsertPolicy($mapper, $entity);
        }
        $this->scheduleWrite($this->pending, $entity, $key, $idKey, deleted: false);
    }

    private function requireInsertPolicy(WriteGraphMapper $mapper, object $entity): void
    {
        if ($mapper->persistMissingIdPolicy($entity) !== 'insert') {
            throw new \RuntimeException('Id not null.');
        }
    }

    private function scheduleWrite(PendingChanges $pending, object $entity, string $key, ?string $id, bool $deleted): void
    {
        if ($deleted) {
            $pending->queueRemoval($entity, $key, $id);
        } elseif ($id === null) {
            $pending->queueInsert($entity, $key);
        } else {
            $pending->queueUpdate($entity, $key);
        }
    }

    /**
     * @param object $entity
     * @return void
     */
    public function remove(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $idKey = IdentityKey::encode($mapper->extractId($entity));
        $this->pending->queueRemoval($entity, $this->entityKey($mapper, $entity, $idKey), $idKey);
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
    public function removeOrphans(object $owner, string $relation, iterable $items): void
    {
        if (!$this->isValidRelationName($relation)) {
            throw new \RuntimeException("Invalid relation name: {$relation}");
        }
        $mapper = $this->mapperRegistry->getWriteMapper($owner::class);
        $children = $keys = [];
        foreach ($this->objects($items, 'removeOrphans') as $child) {
            $children[] = $child;
            $keys[] = IdentityKey::encode($mapper->extractId($child));
        }
        $this->pending->orphanRemovals[] = [$owner, $relation, $children, $keys];
    }

    /**
     * @param object $owner
     * @param string $relation
     * @return void
     */
    public function removeOrphansByOwner(object $owner, string $relation): void
    {
        if (!$this->isValidRelationName($relation)) {
            throw new \RuntimeException("Invalid relation name: {$relation}");
        }
        $mapper = $this->mapperRegistry->getWriteMapper($owner::class);
        $this->pending->orphanRemovalsByOwner[] = [$owner, $relation, IdentityKey::encode($mapper->extractId($owner))];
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
        if ($this->flushMappers !== null) {
            throw new \LogicException('Cannot call flush() while a flush is in progress.');
        }
    }

    private function flushBatch(FlushOptions $options, bool $detectChanges): void
    {
        $this->assertCanFlush();
        $this->flushMappers = [];
        try {
            $this->lastFlushRetries = 0;

            $unchecked = $detectChanges ? $this->computeChangeSets() : $this->pendingCount();

            $events = null;
            if ($this->eventManager !== null) {
                $scope = new TransactionScope($this->transactionExecutor);
                $this->dispatchFlushEvent(Events::PRE_FLUSH, $options, $this->pending);
                $this->dispatchFlushEvent(Events::ON_FLUSH, $options, $this->pending);
                // Freeze event membership and field masks before entity listeners can mutate the queue.
                $events = clone $this->pending;
                $this->dispatchEntityEvents($events, before: true);
                $scope->assertCurrent();
                // Listeners may have switched the stores bound to a shared mapper.
                $this->flushMappers = [];
            }
            if ($events !== null || $unchecked > 0) {
                $this->validateScheduledIdentities($events === null && $detectChanges);
            }

            if ($this->canUseFastSingleStatement($options)) {
                $this->flushOperations();
            } else {
                $write = $this->pendingCount() > 0 ? $this->flushOperations(...) : null;
                $this->executeWrites($options, 'flush', $write, $this->retryPolicy);
            }

            if ($events !== null) {
                $this->dispatchEntityEvents($events, before: false);
                $this->dispatchFlushEvent(Events::POST_FLUSH, $options, $events);
            }
        } finally {
            $this->flushMappers = null;
        }
    }

    /**
     * @param callable(self):mixed $operation
     */
    public function transactional(callable $operation, ?FlushOptions $flushOptions = null): mixed
    {
        $this->assertCanFlush();
        $this->assertTransactionsSupported('transactional');
        return $this->runTransaction(function (TransactionScope $scope) use ($operation, $flushOptions): mixed {
            $result = $operation($this);
            $scope->assertCurrent();
            $this->flush($flushOptions ?? FlushOptions::joinExisting());
            return $result;
        }, restoreOnRollback: clone $this->pending);
    }

    public function clear(): void
    {
        $this->pending = new PendingChanges();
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

    private function flushOperations(?TransactionScope $scope = null): void
    {
        // SQL callbacks can schedule the next batch. They must not mutate this one.
        $batch = $this->pending;
        $this->pending = new PendingChanges();
        try {
            if ($batch->detected !== [] && count($batch->newObjects) + count($batch->dirtyObjects) > 1) {
                $this->mapperRegistry->getSnapshotMap()->captureGraphWrites(
                    fn(\WeakMap $written) => $this->flushEntityWrites($batch, $scope, $written)
                );
            } else {
                $this->flushEntityWrites($batch, $scope);
            }
            foreach ($batch->orphanRemovalsByOwner as [$owner, $relation, $key]) {
                $mapper = $this->flushMapper($owner);
                $this->validateOrphanTarget($mapper, $owner, $key);
                $mapper->removeOrphansByOwner($owner, $relation);
                $scope?->assertCurrent();
            }
            foreach ($batch->orphanRemovals as [$owner, $relation, $items, $keys]) {
                $mapper = $this->flushMapper($owner);
                foreach ($items as $index => $child) {
                    $this->validateOrphanTarget($mapper, $child, $keys[$index]);
                }
                $mapper->removeOrphans($owner, $relation, $items);
                $scope?->assertCurrent();
            }
            if ($batch->removedObjects !== []) {
                foreach ($this->mapperRegistry->sortForDelete($batch->removedObjects) as $key => $entity) {
                    $this->scheduledMapper($entity, $key)->deleteGraph($entity);
                    $scope?->assertCurrent();
                }
            }
        } catch (\Throwable $failure) {
            $this->pending = $batch;
            throw $failure;
        }
    }

    /** @param \WeakMap<object, GraphWrite>|null $written */
    private function flushEntityWrites(PendingChanges $batch, ?TransactionScope $scope, ?\WeakMap $written = null): void
    {
        if ($batch->newObjects !== []) {
            foreach ($this->mapperRegistry->sortForInsert($batch->newObjects) as $key => $entity) {
                $this->scheduledMapper($entity, $key)->insertGraph($entity);
                $scope?->assertCurrent();
            }
        }
        foreach ($batch->dirtyObjects as $key => $entity) {
            $mapper = $this->flushMapper($entity);
            $id = $this->checkedId($mapper, $entity, $key);
            $fields = $batch->dirtyFields[$key] ?? null;
            if (isset($batch->detected[$key])) {
                // An opaque cascade can evict this instance. Its queued values could undo the SQL.
                $managed = $this->mapperRegistry->getIdentityMap()->get($mapper->identityType($entity), $id);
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
                        $fields = $remaining;
                    }
                }
            }
            if ($fields !== null && isset($batch->dirtyFieldsExplicit[$key]) && !$mapper->supportsFieldUpdate($entity)) {
                throw new \RuntimeException('Mapper does not support updateFields for ' . $entity::class);
            }
            $mapper->updateGraph($entity, $fields);
            $scope?->assertCurrent();
        }
    }

    /** An earlier graph or SQL observer can change an object after batch validation. */
    private function scheduledMapper(object $entity, string $key): WriteGraphMapper
    {
        $mapper = $this->flushMapper($entity);
        $this->checkedId($mapper, $entity, $key);
        return $mapper;
    }

    /** @return ($required is true ? WriteGraphMapper : WriteGraphMapper|null) */
    private function flushMapper(object $entity, bool $required = true): ?WriteGraphMapper
    {
        return $this->flushMappers[$entity::class] ??= $this->mapperRegistry->getWriteMapper($entity::class, $required);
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

    private function canUseFastSingleStatement(FlushOptions $options): bool
    {
        if (!$options->fastSingleStatementEnabled() || $this->transactionExecutor->getLevel() > 0
            || $this->pendingCount() !== 1) {
            return false;
        }

        $fields = null;
        if ($this->pending->newObjects !== []) {
            $entity = reset($this->pending->newObjects);
            $operation = FastPathWriteGraphMapper::OP_INSERT;
        } elseif ($this->pending->dirtyObjects !== []) {
            $key = array_key_first($this->pending->dirtyObjects);
            $entity = $this->pending->dirtyObjects[$key];
            $operation = FastPathWriteGraphMapper::OP_UPDATE;
            $fields = $this->pending->dirtyFields[$key] ?? null;
        } elseif ($this->pending->removedObjects !== []) {
            $entity = reset($this->pending->removedObjects);
            $operation = FastPathWriteGraphMapper::OP_DELETE;
        } else {
            return false;
        }

        $mapper = $this->flushMapper($entity);
        return $mapper instanceof FastPathWriteGraphMapper
            && $mapper->supportsSingleStatementFastPath($entity, $operation, $fields);
    }

    private function shouldUseOuterTransaction(FlushOptions $options): bool
    {
        return match ($options->transactionScope()) {
            FlushOptions::TRANSACTION_NONE => true,
            FlushOptions::TRANSACTION_JOIN_EXISTING => $this->transactionExecutor->getLevel() > 0,
            default => false,
        };
    }

    /** @return int Number of explicit writes still requiring an identity check. */
    private function computeChangeSets(): int
    {
        $unchecked = $this->pendingCount();
        foreach ($this->mapperRegistry->getIdentityMap()->getAll() as $key => $entity) {
            $class = $entity::class;
            $mapper = $this->flushMapper($entity, required: false);
            if ($mapper === null) {
                continue;
            }
            $idKey = IdentityKey::encode($mapper->extractId($entity));
            if ($idKey === null || $mapper->identityType($entity) . ':' . $idKey !== $key) {
                throw new \RuntimeException('Managed entity identifier changed for ' . $class);
            }
            $scheduled = $this->pending->scheduled($key);
            if ($scheduled === $entity) {
                $unchecked--;
                continue;
            }
            if ($scheduled === null) {
                $this->detectChanges($entity, $mapper, $idKey, $key, automatic: true);
            }
        }
        return $unchecked;
    }

    private function entityKey(WriteGraphMapper $mapper, object $entity, ?string $idKey): string
    {
        return $idKey === null ? '@' . spl_object_id($entity) : $mapper->identityType($entity) . ':' . $idKey;
    }

    private function checkedId(WriteGraphMapper $mapper, object $entity, ?string $scheduledKey): ?string
    {
        $id = IdentityKey::encode($mapper->extractId($entity));
        if ($scheduledKey !== null && $scheduledKey !== $this->entityKey($mapper, $entity, $id)) {
            throw new \RuntimeException('Scheduled entity identifier changed for ' . $entity::class);
        }
        return $id;
    }

    private function validateScheduledIdentities(bool $managedChecked): void
    {
        $identity = $this->mapperRegistry->getIdentityMap();
        // Managed entities were just checked by computeChangeSets unless a listener could have changed them.
        $managed = $identity->getAll();
        foreach ([$this->pending->newObjects, $this->pending->dirtyObjects, $this->pending->removedObjects] as $items) {
            foreach ($items as $key => $entity) {
                $same = ($managed[$key] ?? null) === $entity;
                if ($managedChecked && $same) {
                    continue;
                }
                $mapper = $this->flushMapper($entity);
                $id = $this->checkedId($mapper, $entity, $key);
                if (!$same) {
                    $identity->managedForWrite($mapper->identityType($entity), $id, $entity);
                }
            }
        }
        foreach ($this->pending->orphanRemovalsByOwner as [$owner, , $key]) {
            $this->validateOrphanTarget($this->flushMapper($owner), $owner, $key);
        }
        foreach ($this->pending->orphanRemovals as [$owner, , $children, $keys]) {
            $mapper = $this->flushMapper($owner);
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
        $this->mapperRegistry->getIdentityMap()->managedForWrite($mapper->identityType($target), $key, $target);
    }

    private function isValidRelationName(string $relation): bool
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $relation) === 1;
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
            if ($field === null || $field === '' || !$this->isValidRelationName($field)) {
                $label = is_string($value) ? $value : (is_string($key) ? $key : '');
                throw new \RuntimeException("Invalid dirty field name: {$label}");
            }
            $out[$field] = true;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $previous
     * @param array<string, mixed> $current
     * @return array<string, true>
     */
    private function diffSnapshotFields(array $previous, array $current): array
    {
        $changed = [];
        foreach ($current as $key => $value) {
            if (!array_key_exists($key, $previous) || $previous[$key] !== $value) {
                $changed[$key] = true;
            }
        }
        foreach ($previous as $key => $_) {
            if (!array_key_exists($key, $current)) {
                $changed[$key] = true;
            }
        }
        return $changed;
    }

    /**
     * @param array<string, object> $items
     * @param array<string, WriteGraphMapper> $mappers
     * @return array<string, ?string>
     */
    private function validateBatch(array $items, array $mappers, bool $allowAssignedIds = false): array
    {
        $identity = $this->mapperRegistry->getIdentityMap();
        $ids = $assigned = [];
        foreach ($items as $key => $entity) {
            $mapper = $mappers[$entity::class];
            $new = $allowAssignedIds && $key === $this->entityKey($mapper, $entity, null);
            $id = $this->checkedId($mapper, $entity, $new ? null : $key);
            $identity->managedForWrite($mapper->identityType($entity), $id, $entity);
            if ($new && $id !== null) {
                $target = $this->entityKey($mapper, $entity, $id);
                PendingChanges::assertSameInstance($items[$target] ?? $assigned[$target] ?? null, $entity);
                $assigned[$target] = $entity;
            }
            $ids[$key] = $id;
        }
        return $ids;
    }

    /**
     * @param array<string, object> $items
     * @param array<string, WriteGraphMapper> $mappers
     * @param callable(array<object>):mixed $operation
     */
    private function executeBulk(
        array $items,
        array $mappers,
        callable $operation,
        FlushOptions $options,
        bool $deleted
    ): void {
        $write = function (TransactionScope $scope) use ($operation, $items, $mappers, $deleted): void {
            // The preceding flush may have queued work after commit. Keep its original queue
            // intact until both the bulk operation and its commit have succeeded.
            $this->pending = clone $this->pending;
            $input = array_values($items);
            $written = $this->mapperRegistry->getSnapshotMap()->captureGraphWrites(
                static fn() => $operation($input)
            );
            $scope->assertCurrent();
            // Check the entire batch before touching either map, even without a transaction.
            $ids = $this->validateBatch($items, $mappers, allowAssignedIds: !$deleted);
            $this->syncBulkState($items, $mappers, $ids, $deleted, $written);
        };
        $this->flushMappers = $mappers;
        try {
            $this->executeWrites($options, 'bulk operation', $write);
        } finally {
            $this->flushMappers = null;
        }
    }

    /**
     * @param array<string, object> $items
     * @param array<string, WriteGraphMapper> $mappers
     * @param array<string, ?string> $ids
     * @param \WeakMap<object, GraphWrite> $written
     */
    private function syncBulkState(array $items, array $mappers, array $ids, bool $deleted, \WeakMap $written): void
    {
        $identity = $this->mapperRegistry->getIdentityMap();
        $snapshots = $this->mapperRegistry->getSnapshotMap();
        $regions = [];
        foreach ($items as $original => $entity) {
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
        $tx = $this->transactionExecutor;
        foreach ($regions as $type => $mapper) {
            $evict = static fn() => $mapper->evictEntityRegion($type);
            if ($tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
                $tx->addAfterCommitCallback($evict, synchronize: true);
            } else {
                $evict();
            }
        }
    }

    /**
     * @param iterable<mixed> $entities
     * @return \Generator<int, object>
     */
    private function objects(iterable $entities, string $method): \Generator
    {
        foreach ($entities as $entity) {
            if (!is_object($entity)) {
                throw new \InvalidArgumentException("{$method} expects iterable<object>.");
            }
            yield $entity;
        }
    }

    private function assertPositiveInt(int $value, string $label): void
    {
        if ($value < 1) {
            throw new \InvalidArgumentException("{$label} must be >= 1");
        }
    }

    /** @param (callable(TransactionScope):void)|null $write */
    private function executeWrites(
        FlushOptions $options,
        string $context,
        ?callable $write,
        ?RetryPolicy $retry = null
    ): void {
        $begin = !$this->shouldUseOuterTransaction($options);
        if ($begin) {
            $this->assertTransactionsSupported($context);
        }
        if ($write === null) {
            return;
        }

        $tx = $this->transactionExecutor;
        $operation = function (TransactionScope $scope) use ($write): void {
            $tx = $scope->executor;
            if (!$tx instanceof TransactionHookExecutor || $tx->getLevel() === 0) {
                $write($scope);
                return;
            }
            $this->mapperRegistry->getIdentityMap()->trackWrites(
                $scope,
                fn(TransactionScope $scope) => $this->mapperRegistry->getSnapshotMap()->trackWrites($scope, $write)
            );
        };
        if ($begin) {
            $this->runTransaction($operation, $this->pending, $retry);
        } else {
            $incoming = $this->pending;
            try {
                $operation(new TransactionScope($tx));
            } catch (\Throwable $error) {
                $this->pending = $incoming;
                throw $error;
            }
        }
    }

    /** @param callable(TransactionScope):mixed $operation */
    private function runTransaction(
        callable $operation,
        PendingChanges $restoreOnRollback,
        ?RetryPolicy $retry = null
    ): mixed {
        $tx = $this->transactionExecutor;
        $parentId = $retry === null ? null : $tx->getScopeId();
        for ($attempt = 0; ; $attempt++) {
            if (!$tx->beginTransaction()) {
                throw new \RuntimeException('Failed to begin transaction');
            }

            $scope = new TransactionScope($tx);
            $committing = false;
            try {
                $result = $operation($scope);
                $committing = true;
                if (!$scope->commit()) {
                    throw new \RuntimeException('Failed to commit transaction');
                }
                return $result;
            } catch (\Throwable $e) {
                if ($committing && $e instanceof AfterCommitException) {
                    throw $e;
                }
                $this->pending = $restoreOnRollback;
                $batch = clone $restoreOnRollback;
                try {
                    $rolledBack = $scope->rollBack();
                } catch (AfterRollbackException $failure) {
                    throw new AfterRollbackException($failure->callbackFailure, $e);
                } catch (\Throwable $failure) {
                    throw new \RuntimeException(
                        'Unable to confirm rollback after ' . $e::class . '. ' . $failure->getMessage(),
                        0,
                        $e
                    );
                }
                // Savepoint rollback can end the parent, and a hook can replace it at the same depth.
                if (!$rolledBack || $retry === null || $tx->getScopeId() !== $parentId
                    || !$retry->shouldRetry($e, $attempt)
                    || !$this->pending->sameBatch($batch)) {
                    throw $e;
                }
                // Rollback hooks can change IDs even when the scheduled instances are unchanged.
                $this->flushMappers = [];
                $this->validateScheduledIdentities(false);
                $delay = $retry->delayMs($attempt);
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
                $this->lastFlushRetries++;
                $this->totalRetries++;
            }
        }
    }

    private function assertTransactionsSupported(string $context): void
    {
        if (!$this->transactionExecutor instanceof TransactionCapabilitiesProvider) {
            return;
        }
        if ($this->transactionExecutor->supportsTransactions()) {
            return;
        }
        $name = $this->transactionExecutor->getName();
        throw new \RuntimeException(
            "Transaction executor '{$name}' does not support transactions ({$context})"
        );
    }

}
