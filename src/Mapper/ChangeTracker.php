<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** The scheduling operations available to lifecycle listeners. */
interface ChangeTracker
{
    public function pendingCount(): int;

    public function add(object $entity): void;

    public function persist(object $entity): void;

    /** @param list<string>|array<string, bool>|null $fields */
    public function markDirty(object $entity, ?array $fields = null): void;

    public function remove(object $entity): void;

    /** @param iterable<object> $items */
    public function removeOrphans(object $owner, string $relation, iterable $items): void;

    public function removeOrphansByOwner(object $owner, string $relation): void;
}
