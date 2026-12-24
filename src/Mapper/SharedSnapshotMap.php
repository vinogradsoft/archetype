<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;

/** @phpstan-type GraphWrite array{key: string, fields: array<string, bool>|null} */
final class SharedSnapshotMap
{
    /** @use TracksMapChanges<array<string, mixed>> */
    use TracksMapChanges {
        clear as private clearEntries;
    }

    /** @var list<\WeakMap<object, GraphWrite>> */
    private array $writeCaptures = [];

    /** @var \WeakMap<object, array<string, true>>|null Properties actually read, independent of the update mask. */
    private ?\WeakMap $loaded = null;

    /** @var \WeakReference<SharedIdentityMap>|null */
    private readonly ?\WeakReference $identities;

    public function __construct(?SharedIdentityMap $identities = null)
    {
        $this->identities = $identities === null ? null : \WeakReference::create($identities);
    }

    public function clear(): void
    {
        $this->clearEntries();
        // A deleted object can return on rollback. Its projection must survive a snapshot-only clear.
        if ($this->identities?->get()?->cleared !== false) {
            $this->loaded = null;
        }
    }

    /**
     * @internal
     * @param array<string, true> $properties
     */
    public function recordLoaded(object $entity, array $properties): void
    {
        $this->loaded ??= new \WeakMap();
        $this->loaded[$entity] = isset($this->loaded[$entity]) ? $properties + $this->loaded[$entity] : $properties;
    }

    /** @internal Newly constructed and explicitly attached objects are supplied by the application. */
    public function recordRelation(
        object $entity,
        string $property,
        ?TransactionExecutor $tx,
        ?TransactionExecutor $source = null,
    ): void {
        if (!isset($this->loaded[$entity]) || isset($this->loaded[$entity][$property])) {
            return;
        }
        $this->loaded[$entity][$property] = true;
        if ($tx === null && $source === null) {
            return;
        }
        // The relation follows the object's lifetime, independent of snapshot entry rollbacks.
        $projections = \WeakReference::create($this->loaded);
        $target = \WeakReference::create($entity);
        $forget = static function () use ($projections, $target, $property): void {
            $loaded = $projections->get();
            $owner = $target->get();
            if ($owner !== null && isset($loaded[$owner])) {
                $properties = $loaded[$owner];
                unset($properties[$property]);
                $loaded[$owner] = $properties;
            }
        };
        if ($tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
            $tx->addAfterRollbackCallback($forget);
        }
        if ($source !== $tx && $source instanceof TransactionHookExecutor && $source->getLevel() > 0) {
            $source->addAfterRollbackCallback($forget);
        }
    }

    /**
     * @internal
     * @param array<string, true> $properties
     */
    public function covers(object $entity, array $properties): bool
    {
        $loaded = $this->loaded[$entity] ?? null;
        return $loaded === null || $loaded === $properties || array_diff_key($properties, $loaded) === [];
    }

    /**
     * @internal
     * @param array<string, true> $properties
     */
    public function requireLoaded(object $entity, array $properties): void
    {
        if (!$this->covers($entity, $properties)) {
            $missing = array_keys(array_diff_key($properties, $this->loaded[$entity]));
            throw new \LogicException('Cannot update partially loaded ' . $entity::class . '. Load ' . implode(', ', $missing) . ' first.');
        }
    }

    /**
     * @internal
     * @return array<string, true>
     */
    public function loadedProperties(object $entity): array
    {
        return $this->loaded[$entity] ?? [];
    }

    /**
     * @internal An identifier is checked separately against the identity key.
     * @param array<string, mixed> $current
     * @param array<string, true> $ids
     */
    public function matches(string $type, string $key, array $current, array $ids): bool
    {
        $previous = $this->get($type, $key);
        if ($previous === null) {
            return false;
        }
        foreach ($current as $property => $value) {
            if (!isset($ids[$property]) && (!array_key_exists($property, $previous) || $previous[$property] !== $value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @internal Track only graph writes in this operation. Reads, attach and snapshot() do not cover pending SQL.
     * @param callable(\WeakMap<object, GraphWrite>):mixed $operation
     * @return \WeakMap<object, GraphWrite>
     */
    public function captureGraphWrites(callable $operation): \WeakMap
    {
        $writes = new \WeakMap();
        $this->writeCaptures[] = $writes;
        try {
            $operation($writes);
            return $writes;
        } finally {
            array_pop($this->writeCaptures);
        }
    }

    /** @return array<string, mixed>|null */
    public function get(string $type, ?string $key): ?array
    {
        return $key === null ? null : $this->lookup($type . ':' . $key);
    }

    /** @return array<string, mixed>|null */
    private function lookup(string $managedKey): ?array
    {
        return $this->map[$managedKey] ?? null;
    }

    /**
     * @internal Compare using the full identity key already checked by UnitOfWork.
     * @return array<string, true>|null Missing snapshots require a full update. An empty diff needs no write.
     */
    public function changedFields(string $managedKey, WriteGraphMapper $mapper, object $entity): ?array
    {
        $previous = $this->lookup($managedKey);
        if ($previous === null) {
            return null;
        }
        $current = $mapper->snapshotEntity($entity);
        if ($previous === $current) {
            return [];
        }

        $changed = [];
        // Two generated maps can track different projections of the same object.
        // A default value outside the original projection is not an edit.
        $fromRead = isset($this->loaded[$entity]);
        foreach ($current as $key => $value) {
            if (array_key_exists($key, $previous) ? $previous[$key] !== $value : !$fromRead) {
                $changed[$key] = true;
            }
        }
        if ($fromRead) {
            return $changed;
        }
        foreach ($previous as $key => $_) {
            if (!array_key_exists($key, $current)) {
                $changed[$key] = true;
            }
        }
        return $changed;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<string, bool>|null $writtenFields Updated keys, or null to replace the entire snapshot.
     */
    public function put(
        string $type,
        ?string $key,
        array $snapshot,
        ?array $writtenFields = null,
        ?TransactionExecutor $transaction = null,
        ?object $writtenEntity = null
    ): void {
        if ($key === null || $writtenFields === []) {
            return;
        }
        $id = $type . ':' . $key;
        if ($writtenFields !== null) {
            $stored = $this->lookup($id) ?? [];
            foreach ($writtenFields as $field => $_) {
                if (array_key_exists($field, $snapshot)) {
                    $stored[$field] = $snapshot[$field];
                } else {
                    unset($stored[$field]);
                }
            }
            $snapshot = $stored;
        }
        if ($transaction !== null || $this->writeScope !== null) {
            $this->recordChange($id, $transaction);
        }
        $this->replace($id, $snapshot);
        if ($writtenEntity !== null && $this->writeCaptures !== []) {
            $this->recordGraphWrite($writtenEntity, $key, $writtenFields, $transaction);
        }
    }

    /**
     * @internal A graph can own the operation without confirming any fields (an empty mask).
     * @param array<string, bool>|null $writtenFields
     */
    public function recordGraphWrite(
        object $writtenEntity,
        ?string $key,
        ?array $writtenFields,
        ?TransactionExecutor $transaction = null,
    ): void {
        if ($key === null || $this->writeCaptures === []) {
            return;
        }
        $capture = $this->writeCaptures[array_key_last($this->writeCaptures)];
        $previous = $capture[$writtenEntity] ?? null;
        if ($previous !== null && $previous['key'] === $key) {
            if ($previous['fields'] === null) {
                return;
            }
            if ($writtenFields !== null) {
                $writtenFields += $previous['fields'];
            }
        }
        $capture[$writtenEntity] = ['key' => $key, 'fields' => $writtenFields];
        $tx = $transaction ?? $this->writeScope?->executor;
        if ($tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
            // A savepoint can roll back and the surrounding callback can keep going.
            $writes = \WeakReference::create($capture);
            $target = \WeakReference::create($writtenEntity);
            $tx->addAfterRollbackCallback(static function () use ($writes, $target, $previous): void {
                $recorded = $writes->get();
                $entity = $target->get();
                if ($recorded === null || $entity === null) {
                    return;
                }
                if ($previous === null) {
                    unset($recorded[$entity]);
                } else {
                    $recorded[$entity] = $previous;
                }
            });
        }
    }

    /** @internal Never record a partially refreshed snapshot as a value to restore. */
    public function discard(string $type, string $key, ?TransactionExecutor $onRollback = null): void
    {
        $id = $type . ':' . $key;
        $this->discardWhen($onRollback, static function (self $store) use ($id): void {
            unset($store->map[$id]);
        });
    }

    /** @param array<string, mixed>|null $snapshot */
    private function replace(string $id, ?array $snapshot): void
    {
        if ($snapshot === null) {
            unset($this->map[$id]);
        } else {
            $this->map[$id] = $snapshot;
        }
    }
}
