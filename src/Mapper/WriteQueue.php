<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/** @internal The live queue is replaced for a flush. Callbacks enqueue into the next batch. */
final class WriteQueue
{
    public PendingChanges $pending;

    public function __construct(public readonly MapperRegistry $registry)
    {
        $this->pending = new PendingChanges();
    }

    public function take(): PendingChanges
    {
        $batch = $this->pending;
        $this->pending = new PendingChanges();
        return $batch;
    }

    /** @param non-empty-array<string, true>|null $diff */
    public function scheduleChanges(
        object $entity,
        WriteGraphMapper $mapper,
        string $key,
        ?array $diff,
        bool $automatic = false
    ): void {
        $fields = null;
        if ($diff !== null) {
            $allowlist = $mapper->updateFieldsAllowlist($entity);
            if ($allowlist !== null) {
                $diff = array_intersect_key($diff, $allowlist);
                if ($diff === []) {
                    return;
                }
            }
            if ($mapper->supportsFieldUpdate($entity)) {
                $fields = $diff;
            }
        }

        $this->pending->queueUpdate($entity, $key, $fields);
        if ($automatic && $diff !== null) {
            $this->pending->detected[$key] = $diff;
        }
    }

    public static function requireInsertPolicy(WriteGraphMapper $mapper, object $entity): void
    {
        if ($mapper->persistMissingIdPolicy($entity) !== 'insert') {
            throw new \RuntimeException('Cannot persist ' . $entity::class . ' without an ID.');
        }
    }

    public static function scheduleWrite(
        PendingChanges $pending,
        object $entity,
        string $key,
        ?string $id,
        bool $deleted,
    ): void
    {
        if ($deleted) {
            $pending->queueRemoval($entity, $key, $id);
        } elseif ($id === null) {
            $pending->queueInsert($entity, $key);
        } else {
            $pending->queueUpdate($entity, $key);
        }
    }

    public static function entityKey(WriteGraphMapper $mapper, object $entity, ?string $idKey): string
    {
        return $idKey === null ? '@' . spl_object_id($entity) : $mapper->identityType($entity) . ':' . $idKey;
    }

    public static function checkedId(WriteGraphMapper $mapper, object $entity, ?string $scheduledKey): ?string
    {
        $id = IdentityKey::encode($mapper->extractId($entity));
        if ($scheduledKey !== null && $scheduledKey !== self::entityKey($mapper, $entity, $id)) {
            throw new \RuntimeException('Scheduled entity identifier changed for ' . $entity::class);
        }
        return $id;
    }

    /**
     * @param iterable<mixed> $entities
     * @return \Generator<int, object>
     */
    public static function objects(iterable $entities, string $method): \Generator
    {
        foreach ($entities as $entity) {
            if (!is_object($entity)) {
                throw new \InvalidArgumentException("{$method} expects iterable<object>.");
            }
            yield $entity;
        }
    }
}
