<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/**
 * Graph writes synchronize the shared identity and snapshot maps for every
 * written entity, including owned children and calls outside UnitOfWork.
 * Pass the written instance to SharedSnapshotMap::put() so flush and bulk
 * operations can identify the fields already written for that instance.
 *
 * @phpstan-type ChangeGroup array{required: array<string, true>, covered: array<string, true>}
 * @phpstan-type ChangeMask array{guards: array<string, string>, groups: array<string, ChangeGroup>}
 */
interface WriteGraphMapper
{
    /**
     * Concrete child types an owner's update can write, including nested cascades.
     * A write is confirmed separately for each instance and field.
     *
     * @var array<string, list<string>>
     */
    public const array OWNED_UPDATES = [];

    /**
     * For change detection only, map each writable snapshot key to its SET guard.
     * A selected group lists required properties and other guards it covers in the same statement.
     * Omit classes where snapshot keys already select their own assignments.
     *
     * @var array<string, ChangeMask>
     */
    public const array CHANGE_MASKS = [];

    /** Register the inserted object and its snapshot under the final ID. */
    public function insertGraph(object $entity): void;

    /**
     * Advance the snapshot for the fields written and evict a stale managed copy.
     *
     * @param array<string, bool>|null $fields
     * @return array<string, bool>|null Written snapshot keys, including generated fields, or null for a full update.
     */
    public function updateGraph(object $entity, ?array $fields = null): ?array;

    /** Evict each deleted object and its snapshot from the shared maps, including the root. */
    public function deleteGraph(object $entity): void;

    /** @param iterable<object> $items */
    public function removeOrphans(object $owner, string $relation, iterable $items): void;

    public function removeOrphansByOwner(object $owner, string $relation): void;

    public function extractId(object $entity): mixed;

    public function identityType(object $entity): string;

    public function persistMissingIdPolicy(object $entity): string;

    /** @return array<string, mixed> */
    public function snapshotEntity(object $entity): array;

    public function supportsFieldUpdate(object $entity): bool;

    /** @return array<string, bool>|null */
    public function updateFieldsAllowlist(object $entity): ?array;
}
