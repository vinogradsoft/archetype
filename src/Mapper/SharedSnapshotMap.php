<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;

/** @phpstan-type GraphWrite array{key: string, fields: array<string, bool>|null} */
final class SharedSnapshotMap
{
    /** @use TracksMapChanges<array<string, mixed>> */
    use TracksMapChanges;

    /** @var list<\WeakMap<object, GraphWrite>> */
    private array $writeCaptures = [];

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
