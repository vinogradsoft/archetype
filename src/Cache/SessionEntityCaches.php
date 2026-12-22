<?php
declare(strict_types=1);

namespace Archetype\Cache;

use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;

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

    /** A graph writer may refresh its own cache after the other mappers have evicted the key. */
    public function evictAfterCommit(
        string $type,
        ?string $key,
        ?TransactionExecutor $tx,
        ?L2CacheApi $writer = null,
    ): void {
        $caches = $this->targets[$type] ?? [];
        if ($writer !== null) {
            unset($caches[spl_object_id($writer)]);
        }
        if ($caches === []) {
            return;
        }
        $evict = static function () use ($caches, $type, $key): void {
            foreach ($caches as [$mapper, $evictKey]) {
                if ($key === null) {
                    $mapper->evictEntityRegion($type);
                } else {
                    $evictKey($type, $key);
                }
            }
        };
        if ($tx instanceof TransactionHookExecutor && $tx->getLevel() > 0) {
            $tx->addAfterCommitCallback($evict, synchronize: true);
        } else {
            $evict();
        }
    }
}
