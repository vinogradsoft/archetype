<?php
declare(strict_types=1);

namespace Archetype\Cache;

use Archetype\Database\Client;
use Archetype\Database\TransactionExecutor;
use Archetype\Database\TransactionHookExecutor;
use Archetype\Database\TransactionScope;

/**
 * @internal Cache of database rows owned by one generated data access class.
 * @phpstan-import-type DbBindValues from Client
 * @phpstan-import-type DbRows from Client
 */
final class QueryResultCache
{
    private readonly L2CacheFactory $factory;
    private readonly ?CacheEvents $events;
    private readonly QueryRevisions $revisions;
    /** @var array<string, Region> */
    private array $stores = [];
    /** @var \WeakMap<TransactionHookExecutor, array<array-key, array{scope: int, callback: \WeakReference<\Closure>}>> */
    private \WeakMap $pending;

    /** @param list<string> $regions */
    public function __construct(
        public readonly array $regions,
        ?L2CacheFactory $factory,
        ?L2CacheLogger $logger,
    ) {
        $this->factory = $factory ?? new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->revisions = $this->factory->getQueryRevisions();
        $this->events = $logger === null ? null : new CacheEvents($logger);
        $this->pending = new \WeakMap();
    }

    /**
     * @param DbBindValues|null $bind
     * @return DbRows
     */
    public function select(
        Client $client,
        string $clientName,
        string $sql,
        ?array $bind,
        string $region,
        bool $read,
        ?int $ttl,
    ): array {
        $floatBytes = '';
        if ($client->getTransactionManager()->getLevel() > 0
            || ($bind !== null && !CachePayload::isCacheable($bind, floatBytes: $floatBytes))) {
            return $client->select($sql, $bind);
        }

        // Capture the revision before SELECT. A write that finishes while the query
        // is running must also invalidate its late result.
        try {
            $stamp = $this->revisions->current($region);
            $store = $this->stores[$region] ??= $this->factory->getQueryRegion($region);
        } catch (\Throwable) {
            $stamp = null;
        }
        if ($stamp === null) {
            return $client->select($sql, $bind);
        }

        // One tuple frames binary strings. Include the doubles' exact bytes because
        // serialize_precision can round them. The prefix excludes pre-upgrade entries.
        $key = 'q2:' . hash('xxh128', serialize([$clientName, $region, $sql, $bind, $floatBytes]));
        if ($read) {
            try {
                $entry = $store->get($key);
            } catch (\Throwable) {
                $entry = null;
            }
            if (is_array($entry) && ($entry['stamp'] ?? null) === $stamp && is_array($entry['rows'] ?? null)) {
                $this->events?->read($region, $key, true);
                return $entry['rows'];
            }
            $this->events?->read($region, $key, false);
        }

        $rows = $client->select($sql, $bind);
        if ($ttl !== null) {
            try {
                if (!CachePayload::isCacheable($rows)) {
                    $store->evict($key);
                    return $rows;
                }
                $lifetime = $this->factory->getRegionsConfiguration()->getLifetime($region);
                $store->put($key, ['stamp' => $stamp, 'rows' => $rows], $lifetime === 0 ? $ttl : $lifetime);
            } catch (\Throwable) {
                return $rows;
            }
            $this->events?->put($region, $key);
        }
        return $rows;
    }

    /** @param list<string>|null $regions */
    public function invalidate(?array $regions = null): void
    {
        $targets = $this->regions;
        if ($regions !== null && $regions !== []) {
            $targets = array_intersect($targets, array_map(trim(...), $regions));
        }
        foreach ($targets as $region) {
            $this->invalidateRegion($region, $this->revisions->beginInvalidation($region));
        }
    }

    /**
     * Reserve the compiler-selected regions before SQL. The caller finishes an
     * autocommit write. A transaction owns its reservations through the outer commit.
     *
     * @param list<string> $regions
     * @return (\Closure():void)|null
     */
    public function beforeWrite(TransactionExecutor $transaction, array $regions = []): ?\Closure
    {
        $targets = $regions === [] ? $this->regions : $regions;
        $transaction = TransactionScope::activeHooks($transaction);
        if ($transaction === null) {
            $reserved = [];
            foreach ($targets as $region) {
                $reserved[$region] = $this->revisions->beginInvalidation($region);
            }
            return function () use ($targets, $reserved): void {
                foreach ($targets as $region) {
                    $this->invalidateRegion($region, $reserved[$region]);
                }
            };
        }
        // A synchronization callback may already have opened another transaction
        // on this executor. Within one root scope a callback survives a released
        // savepoint, but disappears when the savepoint is rolled back.
        $scope = $transaction->getScopeId(1) ?? throw new \LogicException('Missing outer transaction scope.');
        $this->pending[$transaction] ??= [];
        foreach ($targets as $region) {
            $pending = $this->pending[$transaction][$region] ?? null;
            if ($pending !== null && $pending['scope'] === $scope && $pending['callback']->get() !== null) {
                continue;
            }
            $release = $this->revisions->beginInvalidation($region);
            $invalidate = fn() => $this->invalidateRegion($region, $release);
            $transaction->addAfterCommitCallback($invalidate, synchronize: true);
            $transaction->addAfterRollbackCallback(static fn() => $release(false));
            $this->pending[$transaction][$region] = ['scope' => $scope, 'callback' => \WeakReference::create($invalidate)];
        }
        return null;
    }

    /** @param \Closure(bool):void $release */
    private function invalidateRegion(string $region, \Closure $release): void
    {
        try {
            $release(true);
        } catch (\Throwable) {
            try {
                ($this->stores[$region] ??= $this->factory->getQueryRegion($region))->evictAll();
            } catch (\Throwable) {
                // Both operations failed. Do not report an eviction or retry the database write.
                return;
            }
        }
        $this->events?->evict($region);
    }
}
