<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface WriteGraphMapper
{
    public function insertGraph(object $entity): void;

    public function updateGraph(object $entity, ?array $fields = null): void;

    public function deleteGraph(object $entity): void;

    public function removeOrphans(string $relation, iterable $items): void;

    public function removeOrphansByOwner(string $relation, object $owner): void;

    public function extractId(object $entity): mixed;

    public function identityType(object $entity): string;

    public function persistMissingIdPolicy(object $entity): string;

    public function snapshotEntity(object $entity): array;

    public function supportsFieldUpdate(object $entity): bool;

    public function updateFieldsAllowlist(object $entity): ?array;
}
