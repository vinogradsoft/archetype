<?php
declare(strict_types=1);

namespace Archetype\Cache;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;

/** @internal Entity cache regions registered by mappers sharing one session. */
final class SessionEntityCaches
{
    /** @var array<string, array<int, array{L2CacheApi, \Closure(string, string):void}>> */
    private array $targets = [];

    /** @param \Closure(string, string):void $evict */
    public function register(string $type, L2CacheApi $mapper, \Closure $evict): void
    {
        $this->targets[$type][spl_object_id($mapper)] = [$mapper, $evict];
    }

    /** @return array<int, L2CacheApi> Region owners, keyed by mapper instance. */
    public function regionMappers(string $type): array
    {
        return array_map(static fn(array $target): L2CacheApi => $target[0], $this->targets[$type] ?? []);
    }

    /**
     * Reserve invalidation on the original scope. A partial write can narrow
     * the keys in its finally block, without retaining the input objects.
     * @param array<int, string>|null $keys Null means the region, an empty list cancels the action.
     */
    public function reserve(string $type, TransactionHookExecutor $hooks, ?array &$keys): void
    {
        $caches = $this->targets[$type] ?? [];
        if ($caches === []) {
            return;
        }
        $hooks->addAfterCommitCallback(static function () use ($caches, $type, &$keys): void {
            if ($keys === null) {
                self::evict($caches, $type, null);
                return;
            }
            foreach ($keys as $key) {
                self::evict($caches, $type, $key);
            }
        }, synchronize: true);
    }

    /** A graph writer may refresh its own cache after the other mappers have evicted the key. */
    public function evictAfterCommit(
        string $type,
        ?string $key,
        ?TransactionExecutor $tx,
        ?L2CacheApi $writer = null,
    ): void {
        $caches = $this->targets[$type] ?? [];
        if ($writer !== null) {
            $id = spl_object_id($writer);
            if (count($caches) === 1 && isset($caches[$id])) {
                return;
            }
            unset($caches[$id]);
        }
        if ($caches === []) {
            return;
        }
        $hooks = $tx === null ? null : TransactionScope::activeHooks($tx);
        if ($hooks !== null) {
            $hooks->addAfterCommitCallback(static fn() => self::evict($caches, $type, $key), synchronize: true);
        } else {
            self::evict($caches, $type, $key);
        }
    }

    /** @param array<int, array{L2CacheApi, \Closure(string, string):void}> $caches */
    private static function evict(array $caches, string $type, ?string $key): void
    {
        foreach ($caches as [$mapper, $evictKey]) {
            if ($key === null) {
                $mapper->evictEntityRegion($type);
            } else {
                $evictKey($type, $key);
            }
        }
    }
}
