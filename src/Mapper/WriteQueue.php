<?php
declare(strict_types=1);

namespace Archetype\Mapper;

/**
 * @internal The live queue is replaced for a flush. Callbacks enqueue into the next batch.
 * @phpstan-import-type Replay from WriteCollections
 * @phpstan-import-type ChangeMask from WriteGraphMapper
 */
final class WriteQueue
{
    public PendingChanges $pending;
    /** @var Replay|null Weak keys follow the original operation even across a shallow queue restore. */
    private ?\WeakMap $replay = null;

    public function __construct(public readonly MapperRegistry $registry)
    {
        $this->pending = new PendingChanges();
    }

    public static function captureContext(WriteGraphMapper $mapper): ?WriteContext
    {
        return $mapper instanceof ContextualWriteGraphMapper ? new WriteContext($mapper->sessionContext()) : null;
    }

    public function collections(): WriteCollections
    {
        return new WriteCollections($this->replay ??= new \WeakMap());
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
        $fields = $mask = null;
        if ($diff !== null) {
            $mask = $mapper::CHANGE_MASKS[$entity::class] ?? null;
            $allowlist = $mask['guards'] ?? $mapper->updateFieldsAllowlist($entity);
            if ($allowlist !== null) {
                $diff = array_intersect_key($diff, $allowlist);
                if ($diff === []) {
                    return;
                }
            }
            if ($mapper->supportsFieldUpdate($entity)) {
                $fields = $mask === null ? $diff : $this->selectGuards($entity, $diff, $mask);
            }
        }

        $this->pending->queueUpdate(
            $entity, $key, self::captureContext($mapper), $fields, groups: $mask['groups'] ?? [],
        );
        if ($automatic && $diff !== null) {
            // A cascade confirms snapshot keys, even when a different guard triggered the write.
            $this->pending->detected[$key] = $diff;
        }
    }

    /**
     * @param array<string, bool> $changes Writable snapshot keys.
     * @param ChangeMask $mask
     * @return array<string, true>
     */
    public function selectGuards(object $entity, array $changes, array $mask): array
    {
        $fields = [];
        foreach ($changes as $key => $_) {
            $guard = $mask['guards'][$key];
            if (isset($fields[$guard])) {
                continue;
            }
            $fields[$guard] = true;
            if (isset($mask['groups'][$guard])) {
                $this->registry->getSnapshotMap()->requireLoaded($entity, $mask['groups'][$guard]['required']);
            }
        }
        return $fields;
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
        ?WriteContext $write,
    ): void
    {
        if ($deleted) {
            $pending->queueRemoval($entity, $key, $id, $write);
        } elseif ($id === null) {
            $pending->queueInsert($entity, $key, $write);
        } else {
            $pending->queueUpdate($entity, $key, $write);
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
