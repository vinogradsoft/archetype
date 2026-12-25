<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/**
 * @internal A shallow clone preserves the write queue without copying entities.
 * @phpstan-import-type ChangeGroup from WriteGraphMapper
 */
final class PendingChanges
{
    /** @var array<string, WriteContext> Indexed by the same identity key as the operation. */
    public array $contexts = [];
    /** @var array<string, object> */
    public array $dirtyObjects = [];
    /** @var array<string, object> */
    public array $newObjects = [];
    /** @var array<string, object> */
    public array $removedObjects = [];
    /** @var list<array{object, string, list<object>, list<?string>, ?WriteContext}> */
    public array $orphanRemovals = [];
    /** @var list<array{object, string, ?string, ?WriteContext}> */
    public array $orphanRemovalsByOwner = [];
    /** @var array<string, array<string, bool>> */
    public array $dirtyFields = [];
    /** @var array<string, bool> */
    public array $dirtyFieldsExplicit = [];
    /** @var array<string, array<string, bool>> Changed keys for updates scheduled by automatic change detection. */
    public array $detected = [];

    public function mayCoverDetectedUpdates(): bool
    {
        return $this->detected !== [] && count($this->newObjects) + count($this->dirtyObjects) > 1;
    }

    public function count(): int
    {
        return count($this->newObjects)
            + count($this->dirtyObjects)
            + count($this->removedObjects)
            + count($this->orphanRemovals)
            + count($this->orphanRemovalsByOwner);
    }

    public function scheduled(string $key): ?object
    {
        return $this->newObjects[$key] ?? $this->dirtyObjects[$key] ?? $this->removedObjects[$key] ?? null;
    }

    /** References must still point to the exact objects selected for this attempt. */
    public function sameBatch(self $other): bool
    {
        return $this->contexts === $other->contexts
            && $this->newObjects === $other->newObjects
            && $this->dirtyObjects === $other->dirtyObjects
            && $this->removedObjects === $other->removedObjects
            && $this->orphanRemovals === $other->orphanRemovals
            && $this->orphanRemovalsByOwner === $other->orphanRemovalsByOwner
            && $this->dirtyFields === $other->dirtyFields
            && $this->dirtyFieldsExplicit === $other->dirtyFieldsExplicit
            && $this->detected === $other->detected;
    }

    public static function assertSameInstance(?object $scheduled, object $entity): void
    {
        if ($scheduled !== null && $scheduled !== $entity) {
            throw new \RuntimeException('A different instance is already scheduled for ' . $entity::class);
        }
    }

    public function queueInsert(object $entity, string $key, ?WriteContext $write): void
    {
        if ($this->scheduled($key) !== null) {
            throw new \RuntimeException('A write is already scheduled for ' . $entity::class);
        }
        $this->newObjects[$key] = $entity;
        if ($write !== null) {
            $this->contexts[$key] = $write;
        }
    }

    /**
     * @param array<string, bool>|null $fields
     * @param array<string, ChangeGroup> $groups
     */
    public function queueUpdate(
        object $entity,
        string $key,
        ?WriteContext $write,
        ?array $fields = null,
        bool $explicit = false,
        array $groups = [],
    ): void {
        self::assertSameInstance($this->scheduled($key), $entity);
        if (isset($this->removedObjects[$key])) {
            throw new \RuntimeException('Cannot update an entity scheduled for removal.');
        }
        if (isset($this->newObjects[$key])) {
            return;
        }
        unset($this->detected[$key]);
        // An unmasked update already includes any partial request for the same object.
        if (isset($this->dirtyObjects[$key])) {
            if (!isset($this->dirtyFields[$key])) {
                return;
            }
            if ($fields === null) {
                unset($this->dirtyFields[$key], $this->dirtyFieldsExplicit[$key]);
                return;
            }
        }
        // Combining masks still produces one SQL operation with the original actor.
        if ($write !== null) {
            $this->contexts[$key] ??= $write;
        }
        $this->dirtyObjects[$key] = $entity;
        if ($fields !== null) {
            $fields = ($this->dirtyFields[$key] ?? []) + $fields;
            if ($groups !== [] && !$explicit && !isset($this->dirtyFieldsExplicit[$key])) {
                $fields = self::omitCoveredGuards($fields, $groups);
            }
            $this->dirtyFields[$key] = $fields;
        }
        if ($explicit) {
            $this->dirtyFieldsExplicit[$key] = true;
        }
    }

    /**
     * A later markDirty() can select a group containing an earlier single assignment.
     * @param array<string, bool> $fields
     * @param array<string, ChangeGroup> $groups
     * @return array<string, bool>
     */
    public static function omitCoveredGuards(array $fields, array $groups): array
    {
        $covered = [];
        foreach ($fields as $guard => $_) {
            $covered += $groups[$guard]['covered'] ?? [];
        }
        return $covered === [] ? $fields : array_diff_key($fields, $covered);
    }

    public function queueRemoval(object $entity, string $key, ?string $id, ?WriteContext $write): void
    {
        self::assertSameInstance($this->scheduled($key), $entity);
        if (isset($this->newObjects[$key])) {
            unset($this->newObjects[$key], $this->contexts[$key]);
            return;
        }

        if ($id === null) {
            throw new \RuntimeException('Cannot remove ' . $entity::class . ' without an ID.');
        }
        unset($this->dirtyObjects[$key], $this->dirtyFields[$key], $this->dirtyFieldsExplicit[$key], $this->detected[$key]);
        if ($write !== null && !isset($this->removedObjects[$key])) {
            $this->contexts[$key] = $write;
        }
        $this->removedObjects[$key] = $entity;
    }
}
