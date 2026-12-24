<?php
declare(strict_types=1);

namespace Archetype\Mapper;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;

final class SharedIdentityMap
{
    /** @use TracksMapChanges<object> */
    use TracksMapChanges {
        clear as private clearEntries;
    }

    /** @var array<class-string, array<string, \ReflectionProperty>> */
    private static array $relationSlots = [];

    /** @var array<int, true>|null Object IDs are retained only while the map owns the corresponding instances. */
    private ?array $members = null;

    /** @var \WeakMap<object, true>|null A pending write can outlive the identity entry it references. */
    private ?\WeakMap $discarded = null;

    /** @internal An empty map can still restore identities on rollback. Only clear() cancels those restorations. */
    public private(set) bool $cleared = false;

    public function get(string $type, ?string $key): ?object
    {
        if ($key === null) {
            return null;
        }
        $id = $type . ':' . $key;
        return $this->map[$id] ?? null;
    }

    public function put(string $type, ?string $key, object $entity, ?TransactionExecutor $transaction = null): void
    {
        if ($key === null) {
            return;
        }
        $id = $type . ':' . $key;
        if ($transaction !== null || $this->writeScope !== null) {
            $this->recordChange($id, $transaction);
        }
        $this->cleared = false;
        $this->replace($id, $entity);
    }

    /**
     * @internal A read can replace a link on an existing object without changing its scalar snapshot.
     * @param literal-string $property
     */
    public function trackRelation(TransactionExecutor $tx, object $owner, string $property, mixed $assigned): void
    {
        if (!$tx instanceof TransactionHookExecutor || $tx->getLevel() === 0) {
            return;
        }
        $slot = self::$relationSlots[$owner::class][$property] ?? null;
        if ($slot === null) {
            $slot = MappedProperty::find(new \ReflectionClass($owner), $property);
            if ($slot !== null) {
                if ($slot->isStatic() || $slot->isVirtual() || $slot->isReadOnly()) {
                    return;
                }
                self::$relationSlots[$owner::class][$property] = $slot;
            }
        }
        // A dynamic property belongs only to this instance. Never cache it by class.
        if ($slot === null && property_exists($owner, $property)) {
            $slot = new \ReflectionProperty($owner, $property);
        }
        $initialized = $slot?->isInitialized($owner) ?? false;
        if (!$initialized && $slot?->hasHooks() === true) {
            return; // PHP cannot unset a hooked property.
        }
        $previous = $initialized ? $slot->getRawValue($owner) : null;
        if ($initialized && $previous === $assigned) {
            return;
        }
        $map = \WeakReference::create($this);
        $generation = $this->generation;
        $target = \WeakReference::create($owner);
        $tx->addAfterRollbackCallback(static function () use ($map, $generation, $target, $slot, $property, $initialized, $previous, $assigned): void {
            $object = $target->get();
            if ($map->get()?->generation !== $generation || $object === null) {
                return;
            }
            if ($slot === null) {
                // A missing field may have been created by hydration, or handled by __set.
                if (!property_exists($object, $property)) {
                    return;
                }
                $slot = new \ReflectionProperty($object, $property);
            }
            if (!$slot->isInitialized($object) || $slot->getRawValue($object) !== $assigned) {
                return;
            }
            if ($initialized) {
                $slot->setRawValue($object, $previous);
            } else {
                MappedProperty::uninitialize($object, $slot->getDeclaringClass(), $property);
            }
        });
    }

    /**
     * @internal An explicit write may use a detached copy, but a managed object cannot change its key.
     */
    public function managedForWrite(string $type, ?string $key, object $entity): ?object
    {
        if (isset($this->discarded[$entity])) {
            throw new \LogicException('Cannot write an object from a discarded locked refresh. Clear pending changes and reload ' . $entity::class);
        }
        if ($this->map === []) {
            return null;
        }
        $managed = $this->get($type, $key);
        if ($managed === $entity) {
            return $managed;
        }
        if ($this->members === null) {
            $this->members = [];
            foreach ($this->map as $stored) {
                $this->members[spl_object_id($stored)] = true;
            }
        }
        if (isset($this->members[spl_object_id($entity)])) {
            throw new \RuntimeException('Managed entity identifier changed for ' . $entity::class);
        }
        return $managed;
    }

    /** @internal An in-place refresh can invalidate references still held by pending writes. */
    public function discard(string $type, string $key, object $entity, ?TransactionExecutor $onRollback = null): void
    {
        $id = $type . ':' . $key;
        $target = \WeakReference::create($entity);
        $this->discardWhen($onRollback, static function (self $store) use ($id, $target): void {
            $entry = $target->get();
            if ($entry === null) {
                return;
            }
            $store->discarded ??= new \WeakMap();
            $store->discarded[$entry] = true;
            if (($store->map[$id] ?? null) === $entry) {
                $store->replace($id, null);
            }
        });
    }

    private function replace(string $id, ?object $entity): void
    {
        if ($this->members !== null && isset($this->map[$id])) {
            unset($this->members[spl_object_id($this->map[$id])]);
        }
        if ($entity === null || isset($this->discarded[$entity])) {
            unset($this->map[$id]);
        } else {
            if ($this->members !== null) {
                $this->members[spl_object_id($entity)] = true;
            }
            $this->map[$id] = $entity;
        }
    }

    public function clear(): void
    {
        $this->clearEntries();
        $this->members = null;
        $this->discarded = null;
        $this->cleared = true;
    }

    /** @return array<string, object> */
    public function getAll(): array
    {
        return $this->map;
    }
}
