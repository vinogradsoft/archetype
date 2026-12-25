<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** A queued graph can need an operation identity for cursor replay, authorized policy values, or both. */
interface ContextualWriteGraphMapper extends WriteGraphMapper, ManagedMapper
{
    /**
     * Check a complete operation before a batch starts. No DML or managed state changes.
     * Pass the same collections to the write and all descendants, including on automatic retry.
     * @param 'insert'|'update'|'delete'|'orphans'|'byOwner' $operation
     * @param array<string, bool>|null $fields
     * @param list<object>|null $items
     * @param \WeakMap<object, true>|null $covered Full graph writes which also cover a detected update.
     */
    public function validateWriteContext(
        WriteContext $write,
        object $entity,
        string $operation,
        WriteCollections $collections,
        ?array $fields = null,
        ?string $relation = null,
        ?array $items = null,
        ?\WeakMap $covered = null,
    ): void;

    public function insertGraph(object $entity, ?WriteContext $write = null, ?WriteCollections $collections = null): void;

    /**
     * @param array<string, bool>|null $fields
     * @return array<string, bool>|null
     */
    public function updateGraph(
        object $entity,
        ?array $fields = null,
        ?WriteContext $write = null,
        ?WriteCollections $collections = null,
    ): ?array;

    public function deleteGraph(object $entity, ?WriteContext $write = null, ?WriteCollections $collections = null): void;

    /** @param iterable<object> $items */
    public function removeOrphans(
        object $owner,
        string $relation,
        iterable $items,
        ?WriteContext $write = null,
        ?WriteCollections $collections = null,
    ): void;

    public function removeOrphansByOwner(
        object $owner,
        string $relation,
        ?WriteContext $write = null,
        ?WriteCollections $collections = null,
    ): void;
}
