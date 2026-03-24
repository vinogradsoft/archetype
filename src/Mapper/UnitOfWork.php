<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\RetryPolicy;
use Archetype\Database\TransactionCapabilitiesProvider;
use Archetype\Database\TransactionExecutor;
use Archetype\Event\EntityEventArgs;
use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Event\FlushEventArgs;

class UnitOfWork
{

    protected array $dirtyObjects = [];
    protected array $newObjects = [];
    protected array $removedObjects = [];
    protected array $orphanRemovals = [];
    protected array $orphanRemovalsByOwner = [];
    protected array $snapshots = [];
    protected array $dirtyFields = [];
    protected array $dirtyFieldsExplicit = [];
    protected MapperRegistry $mapperRegistry;
    protected TransactionExecutor $transactionExecutor;
    protected SharedSnapshotMap $snapshotStore;
    private ?RetryPolicy $retryPolicy = null;
    private ?EventManager $eventManager = null;
    private bool $autoDetectChanges = true;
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
        $this->mapperRegistry = $mapperRegistry;
        $this->transactionExecutor = $transactionExecutor;
        $this->snapshotStore = $mapperRegistry->getSnapshotMap();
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
        return count($this->newObjects)
            + count($this->dirtyObjects)
            + count($this->removedObjects)
            + count($this->orphanRemovals)
            + count($this->orphanRemovalsByOwner);
    }

    /**
     *
     */
    public function flushEvery(int $batchSize, ?FlushOptions $options = null): bool
    {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('batchSize must be >= 1');
        }
        if ($this->pendingCount() < $batchSize) {
            return false;
        }
        $this->flush($options);
        return true;
    }

    /**
     *
     */
    public function flushPending(?FlushOptions $options = null): bool
    {
        if ($this->pendingCount() === 0) {
            return false;
        }
        $this->flush($options);
        return true;
    }

    /**
     *
     *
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
        $flushOptions ??= FlushOptions::perFlush();
        $this->assertPositiveInt($bulkThreshold, 'bulkThreshold');
        $this->assertPositiveInt($flushEvery, 'flushEvery');

        $items = $this->materializeEntityList($entities, 'persistAll');
        if ($items === []) {
            return 0;
        }

        if ($bulkOperation !== null && count($items) >= $bulkThreshold) {
            $this->flushPending($flushOptions);
            $this->runBulkOperation($bulkOperation, $items, $flushOptions);
            foreach ($items as $entity) {
                $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
                $this->refreshSnapshot($entity, $mapper);
            }
            return count($items);
        }

        foreach ($items as $entity) {
            $this->persist($entity);
            $this->flushEvery($flushEvery, $flushOptions);
        }
        $this->flushPending($flushOptions);
        return count($items);
    }

    /**
     *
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
        $flushOptions ??= FlushOptions::perFlush();
        $this->assertPositiveInt($bulkThreshold, 'bulkThreshold');
        $this->assertPositiveInt($flushEvery, 'flushEvery');

        $items = $this->materializeEntityList($entities, 'removeAll');
        if ($items === []) {
            return 0;
        }

        if ($bulkOperation !== null && count($items) >= $bulkThreshold) {
            $this->flushPending($flushOptions);
            $this->runBulkOperation($bulkOperation, $items, $flushOptions);
            foreach ($items as $entity) {
                $this->evictEntityState($entity);
            }
            return count($items);
        }

        foreach ($items as $entity) {
            $this->remove($entity);
            $this->flushEvery($flushEvery, $flushOptions);
        }
        $this->flushPending($flushOptions);
        return count($items);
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
        $key = $this->entityKey($entity, true);
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $snapshot = $mapper->snapshotEntity($entity);
        $this->snapshots[$key] = $snapshot;
        $idKey = $this->entityIdKey($entity, $mapper);
        if ($idKey !== null) {
            $identityType = $mapper->identityType($entity);
            $this->snapshotStore->put($identityType, $idKey, $snapshot);
        }
    }

    /**
     * @param object $entity
     * @param string[]|null $fields
     * @return void
     */
    public function markDirty(object $entity, ?array $fields = null): void
    {
        $key = $this->entityKey($entity, true);
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);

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
            if (isset($this->dirtyFields[$key])) {
                $this->dirtyFields[$key] = $this->dirtyFields[$key] + $normalized;
            } else {
                $this->dirtyFields[$key] = $normalized;
            }
            $this->dirtyFieldsExplicit[$key] = true;
            $this->update($entity);
            return;
        }

        $snapshot = $this->snapshots[$key] ?? null;
        if ($snapshot === null) {
            $idKey = $this->entityIdKey($entity, $mapper);
            if ($idKey !== null) {
                $identityType = $mapper->identityType($entity);
                $snapshot = $this->snapshotStore->get($identityType, $idKey);
                if ($snapshot !== null) {
                    $this->snapshots[$key] = $snapshot;
                }
            }
        }
        if ($snapshot !== null) {
            $current = $mapper->snapshotEntity($entity);
            if ($current === $snapshot) {
                return;
            }
            $diff = $this->diffSnapshotFields($snapshot, $current);
            $allowlist = $mapper->updateFieldsAllowlist($entity);
            if ($allowlist !== null) {
                $diff = array_intersect_key($diff, $allowlist);
                if ($diff === []) {
                    return;
                }
            }
            if ($diff === []) {
                return;
            }
            if ($mapper->supportsFieldUpdate($entity)) {
                if (isset($this->dirtyFields[$key])) {
                    $this->dirtyFields[$key] = $this->dirtyFields[$key] + $diff;
                } else {
                    $this->dirtyFields[$key] = $diff;
                }
                if (!isset($this->dirtyFieldsExplicit[$key])) {
                    $this->dirtyFieldsExplicit[$key] = false;
                }
            }
        }

        $this->update($entity);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function insert(object $entity): void
    {
        $key = $this->entityKey($entity, false);
        $this->isFalse(array_key_exists($key, $this->dirtyObjects), "Object not dirty.",);
        $this->isFalse(array_key_exists($key, $this->removedObjects), "Object not removed.");
        $this->isFalse(array_key_exists($key, $this->newObjects), "Object not already registered new.");
        $this->newObjects[$key] = $entity;
    }

    /**
     * @param object $entity
     * @return void
     */
    public function update(object $entity): void
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $id = $mapper->extractId($entity);
        if ($this->isEmptyId($id)) {
            $policy = $mapper->persistMissingIdPolicy($entity);
            if ($policy === 'insert') {
                $this->insert($entity);
                return;
            }
            throw new \RuntimeException('Id not null.');
        }
        $key = $this->entityKey($entity, true);
        $this->isFalse(array_key_exists($key, $this->removedObjects), "Object not removed.");

        if (!array_key_exists($key, $this->dirtyObjects) && !array_key_exists($key, $this->newObjects)) {
            $this->dirtyObjects[$key] = $entity;
        }
    }

    /**
     * @param object $entity
     * @return void
     */
    public function remove(object $entity): void
    {
        $key = $this->entityKey($entity, false);
        if (array_key_exists($key, $this->newObjects)) {
            unset($this->newObjects[$key]);
            return;
        }

        $key = $this->entityKey($entity, true);
        unset($this->dirtyObjects[$key]);
        $this->evictEntityState($entity);

        if (!array_key_exists($key, $this->removedObjects)) {
            $this->removedObjects[$key] = $entity;
        }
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
     * @param iterable $items
     * @return void
     */
    public function removeOrphans(object $owner, string $relation, iterable $items): void
    {
        if (!$this->isValidRelationName($relation)) {
            throw new \RuntimeException("Invalid relation name: {$relation}");
        }
        $this->orphanRemovals[] = [$owner, $relation, $items];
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
        $this->orphanRemovalsByOwner[] = [$owner, $relation];
    }

    /**
     * @return void
     * @throws \Exception
     */
    public function flush(?FlushOptions $options = null): void
    {
        $options ??= FlushOptions::perFlush();
        $this->lastFlushRetries = 0;

        if ($this->autoDetectChanges) {
            $this->computeChangeSets();
        }

        $this->dispatchFlushEventFromState(Events::PRE_FLUSH, $options);
        $this->dispatchFlushEventFromState(Events::ON_FLUSH, $options);
        $eventPlan = $this->buildEntityEventPlan();
        $this->dispatchPreEntityEvents($eventPlan);

        if ($this->tryFastSingleStatementFlush($options)) {
            $this->clear();
            $this->dispatchPostEntityEvents($eventPlan);
            $this->dispatchPostFlushEvent($options, $eventPlan);
            return;
        }

        if ($this->shouldUseOuterTransaction($options)) {
            $this->flushOperations();
            $this->clear();
            $this->dispatchPostEntityEvents($eventPlan);
            $this->dispatchPostFlushEvent($options, $eventPlan);
            return;
        }

        $this->assertTransactionsSupported('flush');

        $attempt = 0;
        while (true) {
            $this->transactionExecutor->beginTransaction();
            try {
                $this->flushOperations();
                $this->transactionExecutor->commit();
                $this->clear();
                $this->dispatchPostEntityEvents($eventPlan);
                $this->dispatchPostFlushEvent($options, $eventPlan);
                return;
            } catch (\Throwable $e) {
                $this->transactionExecutor->rollBack();
                if ($this->retryPolicy === null || !$this->retryPolicy->shouldRetry($e, $attempt)) {
                    throw $e;
                }
                $delay = $this->retryPolicy->delayMs($attempt);
                if ($delay > 0) {
                    usleep($delay * 1000);
                }
                $this->lastFlushRetries++;
                $this->totalRetries++;
                $attempt++;
            }
        }
    }

    /**
     * @param callable(self):mixed $operation
     * @return mixed
     */
    public function transactional(callable $operation, ?FlushOptions $flushOptions = null): mixed
    {
        $this->assertTransactionsSupported('transactional');
        $this->transactionExecutor->beginTransaction();
        try {
            $result = $operation($this);
            $this->flush($flushOptions ?? FlushOptions::joinExisting());
            $this->transactionExecutor->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->transactionExecutor->rollBack();
            throw $e;
        }
    }

    /**
     * @return void
     */
    public function clear(): void
    {
        $this->removedObjects = [];
        $this->newObjects = [];
        $this->dirtyObjects = [];
        $this->orphanRemovals = [];
        $this->orphanRemovalsByOwner = [];
        $this->snapshots = [];
        $this->dirtyFields = [];
        $this->dirtyFieldsExplicit = [];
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
        $this->snapshotStore->clear();
    }

    /**
     * @return void
     */
    private function performAnInsert(): void
    {
        $sorted = $this->mapperRegistry->sortForInsert($this->newObjects);
        foreach ($sorted as $object) {
            $mapper = $this->mapperRegistry->getWriteMapper($object::class);
            $mapper->insertGraph($object);
            $this->refreshSnapshot($object, $mapper);
        }
    }

    /**
     * @return void
     */
    private function performAnUpdate(): void
    {
        foreach ($this->dirtyObjects as $key => $object) {
            $mapper = $this->mapperRegistry->getWriteMapper($object::class);
            $fields = $this->dirtyFields[$key] ?? null;

            if ($fields !== null && ($this->dirtyFieldsExplicit[$key] ?? false) === true
                && !$mapper->supportsFieldUpdate($object)) {
                $class = $object::class;
                throw new \RuntimeException("Mapper does not support updateFields for {$class}");
            }

            $mapper->updateGraph($object, $fields);
            $this->refreshSnapshot($object, $mapper);
        }
    }

    /**
     * @return void
     */
    private function performAnRemove(): void
    {
        $sorted = $this->mapperRegistry->sortForDelete($this->removedObjects);
        foreach ($sorted as $object) {
            $mapper = $this->mapperRegistry->getWriteMapper($object::class);
            $mapper->deleteGraph($object);
            $idKey = $this->entityIdKey($object, $mapper);
            if ($idKey !== null) {
                $identityType = $mapper->identityType($object);
                $this->snapshotStore->remove($identityType, $idKey);
            }
        }
    }

    /**
     * @return void
     */
    private function performOrphanRemoval(): void
    {
        foreach ($this->orphanRemovalsByOwner as [$owner, $relation]) {
            $mapper = $this->mapperRegistry->getWriteMapper($owner::class);
            $mapper->removeOrphansByOwner($relation, $owner);
        }
        foreach ($this->orphanRemovals as [$owner, $relation, $items]) {
            $mapper = $this->mapperRegistry->getWriteMapper($owner::class);
            $mapper->removeOrphans($relation, $items);
        }
    }

    private function flushOperations(): void
    {
        $this->performAnInsert();
        $this->performAnUpdate();
        $this->performOrphanRemoval();
        $this->performAnRemove();
    }

    /**
     * @return array{
     *   inserts:list<object>,
     *   updates:list<array{entity:object,fields:array<string,bool>|null}>,
     *   removes:list<object>,
     *   orphanCount:int
     * }
     */
    private function buildEntityEventPlan(): array
    {
        $updates = [];
        foreach ($this->dirtyObjects as $key => $entity) {
            $updates[] = [
                'entity' => $entity,
                'fields' => $this->dirtyFields[$key] ?? null,
            ];
        }

        return [
            'inserts' => array_values($this->newObjects),
            'updates' => $updates,
            'removes' => array_values($this->removedObjects),
            'orphanCount' => count($this->orphanRemovals) + count($this->orphanRemovalsByOwner),
        ];
    }

    /**
     * @param array{
     *   inserts:list<object>,
     *   updates:list<array{entity:object,fields:array<string,bool>|null}>,
     *   removes:list<object>,
     *   orphanCount:int
     * } $eventPlan
     */
    private function dispatchPreEntityEvents(array $eventPlan): void
    {
        foreach ($eventPlan['inserts'] as $entity) {
            $this->dispatchEntityEvent(Events::PRE_INSERT, $entity, null);
        }
        foreach ($eventPlan['updates'] as $update) {
            $this->dispatchEntityEvent(Events::PRE_UPDATE, $update['entity'], $update['fields']);
        }
        foreach ($eventPlan['removes'] as $entity) {
            $this->dispatchEntityEvent(Events::PRE_REMOVE, $entity, null);
        }
    }

    /**
     * @param array{
     *   inserts:list<object>,
     *   updates:list<array{entity:object,fields:array<string,bool>|null}>,
     *   removes:list<object>,
     *   orphanCount:int
     * } $eventPlan
     */
    private function dispatchPostEntityEvents(array $eventPlan): void
    {
        foreach ($eventPlan['inserts'] as $entity) {
            $this->dispatchEntityEvent(Events::POST_INSERT, $entity, null);
        }
        foreach ($eventPlan['updates'] as $update) {
            $this->dispatchEntityEvent(Events::POST_UPDATE, $update['entity'], $update['fields']);
        }
        foreach ($eventPlan['removes'] as $entity) {
            $this->dispatchEntityEvent(Events::POST_REMOVE, $entity, null);
        }
    }

    private function dispatchFlushEventFromState(string $eventName, FlushOptions $options): void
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
                count($this->newObjects),
                count($this->dirtyObjects),
                count($this->removedObjects),
                count($this->orphanRemovals) + count($this->orphanRemovalsByOwner)
            )
        );
    }

    /**
     * @param array{
     *   inserts:list<object>,
     *   updates:list<array{entity:object,fields:array<string,bool>|null}>,
     *   removes:list<object>,
     *   orphanCount:int
     * } $eventPlan
     */
    private function dispatchPostFlushEvent(FlushOptions $options, array $eventPlan): void
    {
        $eventManager = $this->eventManager;
        if ($eventManager === null || !$eventManager->shouldDispatch(Events::POST_FLUSH)) {
            return;
        }

        $eventManager->dispatchEvent(
            Events::POST_FLUSH,
            new FlushEventArgs(
                $this,
                $options,
                count($eventPlan['inserts']),
                count($eventPlan['updates']),
                count($eventPlan['removes']),
                $eventPlan['orphanCount']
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

    private function tryFastSingleStatementFlush(FlushOptions $options): bool
    {
        if (!$options->fastSingleStatementEnabled()) {
            return false;
        }

        if ($this->transactionExecutor->getLevel() > 0) {
            return false;
        }

        if ($this->orphanRemovals !== [] || $this->orphanRemovalsByOwner !== []) {
            return false;
        }

        $insertCount = count($this->newObjects);
        $updateCount = count($this->dirtyObjects);
        $deleteCount = count($this->removedObjects);
        if (($insertCount + $updateCount + $deleteCount) !== 1) {
            return false;
        }

        if ($insertCount === 1) {
            $entity = reset($this->newObjects);
            return is_object($entity) && $this->flushSingleInsertFastPath($entity);
        }

        if ($updateCount === 1) {
            $key = array_key_first($this->dirtyObjects);
            if ($key === null) {
                return false;
            }
            $entity = $this->dirtyObjects[$key];
            return $this->flushSingleUpdateFastPath($key, $entity);
        }

        $entity = reset($this->removedObjects);
        return is_object($entity) && $this->flushSingleDeleteFastPath($entity);
    }

    private function flushSingleInsertFastPath(object $entity): bool
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        if (!$this->mapperSupportsFastPath($mapper, $entity, FastPathWriteGraphMapper::OP_INSERT, null)) {
            return false;
        }

        $mapper->insertGraph($entity);
        $this->refreshSnapshot($entity, $mapper);
        return true;
    }

    private function flushSingleUpdateFastPath(string $key, object $entity): bool
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $fields = $this->dirtyFields[$key] ?? null;

        if ($fields !== null && ($this->dirtyFieldsExplicit[$key] ?? false) === true
            && !$mapper->supportsFieldUpdate($entity)) {
            $class = $entity::class;
            throw new \RuntimeException("Mapper does not support updateFields for {$class}");
        }

        if (!$this->mapperSupportsFastPath($mapper, $entity, FastPathWriteGraphMapper::OP_UPDATE, $fields)) {
            return false;
        }

        $mapper->updateGraph($entity, $fields);
        $this->refreshSnapshot($entity, $mapper);
        return true;
    }

    private function flushSingleDeleteFastPath(object $entity): bool
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        if (!$this->mapperSupportsFastPath($mapper, $entity, FastPathWriteGraphMapper::OP_DELETE, null)) {
            return false;
        }

        $mapper->deleteGraph($entity);
        $idKey = $this->entityIdKey($entity, $mapper);
        if ($idKey !== null) {
            $identityType = $mapper->identityType($entity);
            $this->snapshotStore->remove($identityType, $idKey);
        }
        return true;
    }

    private function mapperSupportsFastPath(
        WriteGraphMapper $mapper,
        object $entity,
        string $operation,
        ?array $fields
    ): bool {
        if (!$mapper instanceof FastPathWriteGraphMapper) {
            return false;
        }
        return $mapper->supportsSingleStatementFastPath($entity, $operation, $fields);
    }

    private function shouldUseOuterTransaction(FlushOptions $options): bool
    {
        return match ($options->transactionScope()) {
            FlushOptions::TRANSACTION_NONE => true,
            FlushOptions::TRANSACTION_JOIN_EXISTING => $this->transactionExecutor->getLevel() > 0,
            default => false,
        };
    }

    private function computeChangeSets(): void
    {
        $identityMap = $this->mapperRegistry->getIdentityMap();
        foreach ($identityMap->getAll() as $entity) {
            $class = $entity::class;
            try {
                $mapper = $this->mapperRegistry->getWriteMapper($class);
            } catch (\RuntimeException) {
                continue;
            }
            $id = $mapper->extractId($entity);
            if ($this->isEmptyId($id)) {
                continue;
            }
            $key = $this->entityKey($entity, true);
            if (isset($this->dirtyObjects[$key])
                || isset($this->newObjects[$key])
                || isset($this->removedObjects[$key])) {
                continue;
            }
            $this->markDirty($entity);
        }
    }

    private function entityKey(object $entity, bool $requireId): string|int
    {
        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        $id = $mapper->extractId($entity);
        if ($this->isEmptyId($id)) {
            if ($requireId) {
                throw new \RuntimeException('Id not null.');
            }
            return 'tmp:' . spl_object_id($entity);
        }
        if (is_array($id)) {
            $id = implode('|', array_map(static fn(mixed $value): string => (string)$value, $id));
        }
        return $entity::class . ':' . (string)$id;
    }

    private function entityIdKey(object $entity, ?WriteGraphMapper $mapper): ?string
    {
        $mapper = $mapper ?? $this->mapperRegistry->getWriteMapper($entity::class);
        $id = $mapper->extractId($entity);
        if ($this->isEmptyId($id)) {
            return null;
        }
        if (is_array($id)) {
            $id = implode('|', array_map(static fn(mixed $value): string => (string)$value, $id));
        }
        return (string)$id;
    }

    private function isEmptyId(mixed $id): bool
    {
        if (is_array($id)) {
            foreach ($id as $value) {
                if ($value === null || $value === '' || $value === 0) {
                    return true;
                }
            }
            return false;
        }
        return $id === null || $id === '' || $id === 0;
    }

    private function isValidRelationName(string $relation): bool
    {
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $relation) === 1;
    }

    /**
     * @return array<string, bool>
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

    private function refreshSnapshot(object $entity, WriteGraphMapper $mapper): void
    {
        $idKey = $this->entityIdKey($entity, $mapper);
        if ($idKey === null) {
            return;
        }
        $key = $entity::class . ':' . $idKey;
        $snapshot = $mapper->snapshotEntity($entity);
        $this->snapshots[$key] = $snapshot;
        $identityType = $mapper->identityType($entity);
        $this->snapshotStore->put($identityType, $idKey, $snapshot);
    }

    private function evictEntityState(object $entity): void
    {
        $tmpKey = $this->entityKey($entity, false);
        if (array_key_exists($tmpKey, $this->newObjects)) {
            unset($this->newObjects[$tmpKey]);
            return;
        }

        $mapper = $this->mapperRegistry->getWriteMapper($entity::class);
        if ($this->isEmptyId($mapper->extractId($entity))) {
            return;
        }

        $key = $this->entityKey($entity, true);
        unset($this->snapshots[$key], $this->dirtyFields[$key], $this->dirtyFieldsExplicit[$key]);
        $idKey = $this->entityIdKey($entity, $mapper);
        if ($idKey !== null) {
            $identityType = $mapper->identityType($entity);
            $this->snapshotStore->remove($identityType, $idKey);
        }
    }

    /**
     * @param iterable<object> $entities
     * @return array<object>
     */
    private function materializeEntityList(iterable $entities, string $method): array
    {
        $items = [];
        foreach ($entities as $entity) {
            if (!is_object($entity)) {
                throw new \InvalidArgumentException("{$method} expects iterable<object>.");
            }
            $items[] = $entity;
        }
        return $items;
    }

    private function assertPositiveInt(int $value, string $label): void
    {
        if ($value < 1) {
            throw new \InvalidArgumentException("{$label} must be >= 1");
        }
    }

    /**
     * @param callable(array<object>):mixed $bulkOperation
     * @param array<object> $items
     */
    private function runBulkOperation(callable $bulkOperation, array $items, FlushOptions $options): void
    {
        if ($this->shouldUseOuterTransaction($options)) {
            $bulkOperation($items);
            return;
        }

        $this->assertTransactionsSupported('bulk operation');
        $this->transactionExecutor->beginTransaction();
        try {
            $bulkOperation($items);
            $this->transactionExecutor->commit();
        } catch (\Throwable $e) {
            $this->transactionExecutor->rollBack();
            throw $e;
        }
    }

    /**
     * @param bool $value
     * @param string $message
     * @return void
     */
    private function isFalse(bool $value, string $message): void
    {
        if ($value === true) {
            throw new \RuntimeException($message);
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
