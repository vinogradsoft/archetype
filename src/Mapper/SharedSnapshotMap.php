<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;

/**
 * @phpstan-type GraphWrite array{key: string, fields: array<string, bool>|null}
 * @phpstan-type Projection array{fields: array<string, true>|null, reader: (callable(object):array<string, mixed>)|null}
 */
final class SharedSnapshotMap
{
    /** @use TracksMapChanges<array<string, mixed>> */
    use TracksMapChanges {
        clear as private clearEntries;
    }

    /** @var list<\WeakMap<object, GraphWrite>> */
    private array $writeCaptures = [];

    /** @var \WeakMap<object, Projection>|null Properties actually read, independent of the update mask. */
    private ?\WeakMap $loaded = null;

    /** @var array{from: Projection, to: Projection, result: Projection}|null Shared by consecutive rows of a wider read. */
    private ?array $completion = null;

    /** @var \WeakMap<object, array<string, true>>|null A retained object is still partial after the session ends. */
    private ?\WeakMap $detached = null;

    /** @var array<string, array<string, true>> Fields known to writers sharing this session. */
    private array $updateFields = [];

    private readonly SnapshotProperties $properties;

    /** @var \WeakReference<SharedIdentityMap>|null */
    private readonly ?\WeakReference $identities;

    public function __construct(?SharedIdentityMap $identities = null)
    {
        $this->properties = new SnapshotProperties();
        $this->identities = $identities === null ? null : \WeakReference::create($identities);
    }

    public function clear(): void
    {
        $this->clearEntries();
        $this->completion = null;
        // A deleted object can return on rollback. Its projection must survive a snapshot-only clear.
        if ($this->loaded !== null && $this->identities?->get()?->cleared !== false) {
            foreach ($this->loaded as $entity => $projection) {
                if ($projection['fields'] === null) {
                    continue;
                }
                $this->detached ??= new \WeakMap();
                $this->detached[$entity] = $projection['fields'];
            }
            $this->loaded = null;
        }
    }

    /**
     * @internal
     * @return array<string, true>|null
     */
    public function projection(object $entity): ?array
    {
        return $this->loaded[$entity]['fields'] ?? $this->detached[$entity] ?? null;
    }

    /**
     * @internal
     * @param array<string, true> $fields
     */
    public function registerUpdateFields(string $type, array $fields): void
    {
        $this->updateFields[$type] = ($this->updateFields[$type] ?? []) + $fields;
    }

    /**
     * @internal
     * @param array<string, true> $missing
     * @return array<string, true>
     */
    public function unloadedEdits(object $entity, array $missing): array
    {
        return $missing === [] ? [] : $this->properties->edits($entity, $missing);
    }

    /**
     * @internal Establish a baseline from an application object on attach, merge or explicit snapshot.
     * @param array<string, mixed> $values
     */
    public function setBaseline(string $type, string $key, object $entity, array $values): void
    {
        $known = $this->projection($entity);
        $this->put($type, $key, $known === null ? $values : SnapshotProperties::initializedValues($entity, $values, $known));
    }

    /**
     * @internal Generated readers share a literal projection across rows. A null field mask denotes attach or merge.
     * @param Projection $projection
     * @param list<string> $initialProperties
     */
    public function recordRead(object $entity, array $projection, array $initialProperties = []): void
    {
        if ($projection['fields'] === null) {
            $known = $this->projection($entity);
            if ($known !== null) {
                $projection['fields'] = $known;
            }
        } elseif ($initialProperties !== []) {
            $this->properties->remember($entity, $initialProperties, $projection['fields']);
        }
        if (isset($this->detached[$entity])) {
            unset($this->detached[$entity]);
        }
        $this->loaded ??= new \WeakMap();
        $this->loaded[$entity] = $projection;
    }

    /**
     * @internal
     * @param array<string, true> $properties
     * @param (callable(object):array<string, mixed>)|null $reader
     * @param list<string> $initialProperties Unedited slots outside the completed projection.
     */
    public function recordLoaded(
        object $entity,
        array $properties,
        ?callable $reader = null,
        array $initialProperties = [],
    ): void {
        $known = $this->projection($entity) ?? [];
        if ($initialProperties !== []) {
            $this->properties->remember($entity, $initialProperties, $properties + $known);
        }
        $previous = $this->loaded[$entity] ?? null;
        if ($reader !== null && isset($previous['reader']) && $known !== []) {
            $next = ['fields' => $properties, 'reader' => $reader];
            if ($this->completion !== null && $this->completion['from'] === $previous && $this->completion['to'] === $next) {
                $this->recordRead($entity, $this->completion['result']);
                return;
            }
            // Even overlapping projections can use different getters. Compare retained keys as first read.
            $first = $previous['reader'];
            $result = [
                'fields' => $properties + $known,
                'reader' => static fn(object $object): array => array_intersect_key($first($object), $known) + $reader($object),
            ];
            $this->completion = ['from' => $previous, 'to' => $next, 'result' => $result];
            $this->recordRead($entity, $result);
            return;
        }
        $this->recordRead($entity, [
            'fields' => $properties + $known,
            'reader' => $reader ?? $previous['reader'] ?? null,
        ]);
    }

    /** @internal Newly constructed and explicitly attached objects are supplied by the application. */
    public function recordRelation(
        object $entity,
        string $property,
        ?TransactionExecutor $tx,
        ?TransactionExecutor $source = null,
    ): void {
        if (isset($this->detached[$entity])) {
            $this->recordLoaded($entity, []);
        }
        if (!isset($this->loaded[$entity]['fields']) || isset($this->loaded[$entity]['fields'][$property])) {
            return;
        }
        $this->loaded[$entity]['fields'][$property] = true;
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
                unset($properties['fields'][$property]);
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
        $loaded = $this->projection($entity);
        return $loaded === null || $loaded === $properties || array_diff_key($properties, $loaded) === [];
    }

    /**
     * @internal
     * @param array<string, true> $properties
     */
    public function requireLoaded(object $entity, array $properties): void
    {
        if ($this->covers($entity, $properties)) {
            return;
        }
        $missing = array_diff_key($properties, $this->projection($entity) ?? []);
        $missing = array_diff_key($missing, $this->unloadedEdits($entity, $missing));
        if ($missing !== []) {
            throw new \LogicException('Cannot update partially loaded ' . $entity::class . '. Load ' . implode(', ', array_keys($missing)) . ' first.');
        }
    }

    /**
     * @internal
     * @return array<string, true>
     */
    public function loadedProperties(object $entity): array
    {
        return $this->loaded[$entity]['fields'] ?? [];
    }

    /**
     * @internal A successful write confirms only the fields it actually supplied.
     * @param array<string, mixed> $values
     * @param array<string, bool>|null $fields
     */
    public function recordWritten(object $entity, array $values, ?array $fields, ?TransactionExecutor $tx): void
    {
        $known = $this->projection($entity);
        if ($known === null) {
            return;
        }
        $added = [];
        foreach ($values as $property => $value) {
            if (!isset($known[$property]) && ($fields === null || isset($fields[$property])) && (is_scalar($value) || $value === null)) {
                $added[$property] = true;
            }
        }
        if ($added === []) {
            return;
        }
        $this->recordLoaded($entity, $added);
        if (!$tx instanceof TransactionHookExecutor || $tx->getLevel() === 0) {
            return;
        }
        // Clearing the session detaches the object, but cannot commit a pending database write.
        $store = \WeakReference::create($this);
        $target = \WeakReference::create($entity);
        $tx->addAfterRollbackCallback(static function () use ($store, $target, $added): void {
            $snapshots = $store->get();
            $object = $target->get();
            if ($object === null || $snapshots === null) {
                return;
            }
            if (isset($snapshots->detached[$object])) {
                $snapshots->detached[$object] = array_diff_key($snapshots->detached[$object], $added);
            } elseif (isset($snapshots->loaded[$object]['fields'])) {
                $snapshots->loaded[$object]['fields'] = array_diff_key($snapshots->loaded[$object]['fields'], $added);
            }
        });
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

    /** @internal An unrelated object may share the session. An edit to a tracked field needs a writer. */
    public function hasChangesWithoutMapper(string $managedKey, object $entity): bool
    {
        $previous = $this->lookup($managedKey);
        $reader = $this->loaded[$entity]['reader'] ?? null;
        if ($previous === null) {
            // Generated reads require a full update without a snapshot. An unrelated map entry does not.
            return $reader !== null;
        }
        $fields = $this->updateFields[$entity::class] ?? [];
        $loaded = $this->projection($entity);
        if ($fields !== [] && $loaded !== null && $this->unloadedEdits($entity, array_diff_key($fields, $loaded, $previous)) !== []) {
            return true;
        }
        $current = $reader === null ? [] : $reader($entity);
        if ($previous === $current) {
            return false;
        }
        foreach ($previous as $property => $value) {
            $changed = array_key_exists($property, $current)
                ? $current[$property] !== $value
                : SnapshotProperties::differs($entity, $property, $value);
            if ($changed) {
                return true;
            }
        }
        return false;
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
        $loaded = $this->projection($entity);
        $unseen = [];
        foreach ($current as $key => $value) {
            if (array_key_exists($key, $previous)) {
                if ($previous[$key] !== $value) {
                    $changed[$key] = true;
                }
            } elseif ($loaded === null) {
                $changed[$key] = true;
            } elseif (!isset($loaded[$key])) {
                $unseen[$key] = true;
            }
        }
        if ($loaded !== null) {
            return $changed + $this->unloadedEdits($entity, $unseen);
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
        if ($transaction !== null || $this->writeScope !== null) {
            $this->recordChange($id, $transaction);
        }
        if ($writtenEntity !== null) {
            $this->recordWritten($writtenEntity, $snapshot, $writtenFields, $transaction ?? $this->writeScope?->executor);
        }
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
