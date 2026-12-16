<?php
declare(strict_types=1);

namespace Archetype\Cache;

use Archetype\Database\Client;
use Archetype\Database\TransactionHookExecutor;

/**
 * @internal Cache of database rows owned by one generated data access class.
 * @phpstan-import-type DbBindValues from Client
 * @phpstan-import-type DbRows from Client
 */
final class QueryResultCache
{
    private readonly L2CacheFactory $factory;
    private readonly ?CacheEvents $events;
    private ?TimestampRegion $timestamps = null;
    /** @var array<string, Region> */
    private array $stores = [];
    /** @var \WeakMap<TransactionHookExecutor, \ArrayObject<string, \WeakReference<\Closure>>> */
    private \WeakMap $pending;

    /** @param list<string> $regions */
    public function __construct(
        public readonly array $regions,
        ?L2CacheFactory $factory,
        ?L2CacheLogger $logger,
    ) {
        $this->factory = $factory ?? new ArrayL2CacheFactory(new RegionsConfiguration());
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
        if ($client->getTransactionManager()->getLevel() > 0 || ($bind !== null && !CachePayload::isCacheable($bind))) {
            return $client->select($sql, $bind);
        }

        // Capture the revision before SELECT. A write that finishes while the query
        // is running must also invalidate its late result.
        try {
            $timestamps = $this->timestamps ??= $this->factory->getTimestampRegion();
            $stamp = $timestamps->getTimestamp($region);
            if ($stamp === null) {
                $timestamps->update($region);
                $stamp = $timestamps->getTimestamp($region);
            }
            $store = $this->stores[$region] ??= $this->factory->getQueryRegion($region);
        } catch (\Throwable) {
            $stamp = null;
        }
        if ($stamp === null) {
            return $client->select($sql, $bind);
        }

        $key = hash('xxh128', $clientName . "\0" . $region . "\0" . $sql . "\0" . serialize($bind));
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
                $lifetime = $this->factory->getRegionsConfiguration()->getLifetime($region) ?: $ttl;
                $store->put($key, ['stamp' => $stamp, 'rows' => $rows], $lifetime);
            } catch (\Throwable) {
                return $rows;
            }
            $this->events?->put($region, $key);
        }
        return $rows;
    }

    /** @param list<string>|null $regions */
    public function invalidate(?TransactionHookExecutor $transaction = null, ?array $regions = null): void
    {
        $targets = $this->regions;
        if ($regions !== null && $regions !== []) {
            $targets = array_intersect($targets, array_map(trim(...), $regions));
        }
        if ($transaction === null) {
            foreach ($targets as $region) {
                $this->invalidateRegion($region);
            }
            return;
        }

        // The executor owns the only strong reference. Rollback drops callbacks
        // for its level, while a released savepoint passes them to its parent.
        $pending = $this->pending[$transaction] ??= new \ArrayObject();
        foreach ($targets as $region) {
            if (isset($pending[$region]) && $pending[$region]->get() !== null) {
                continue;
            }
            $invalidate = function () use ($region, $pending): void {
                unset($pending[$region]);
                $this->invalidateRegion($region);
            };
            $transaction->addAfterCommitCallback($invalidate, synchronize: true);
            $pending[$region] = \WeakReference::create($invalidate);
        }
    }

    private function invalidateRegion(string $region): void
    {
        try {
            ($this->timestamps ??= $this->factory->getTimestampRegion())->update($region);
            // Array entries only expire when read. A worker may never request the old keys again.
            $clearEntries = $this->factory instanceof ArrayL2CacheFactory;
        } catch (\Throwable) {
            $clearEntries = true;
        }
        if ($clearEntries) {
            try {
                ($this->stores[$region] ??= $this->factory->getQueryRegion($region))->evictAll();
            } catch (\Throwable) {
                // Cache backend failures cannot roll back a committed write.
            }
        }
        $this->events?->evict($region);
    }
}
