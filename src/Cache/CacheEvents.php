<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @internal Isolate optional diagnostics from cache reads and invalidations. */
final class CacheEvents
{
    private bool $notifying = false;

    public function __construct(private readonly L2CacheLogger $logger)
    {
    }

    public function read(string $region, string $key, bool $hit): void
    {
        $this->notify(fn() => $hit ? $this->logger->hit($region, $key) : $this->logger->miss($region, $key));
    }

    public function put(string $region, string $key): void
    {
        $this->notify(fn() => $this->logger->put($region, $key));
    }

    public function evict(string $region, ?string $key = null): void
    {
        $this->notify(fn() => $key === null ? $this->logger->evictRegion($region) : $this->logger->evict($region, $key));
    }

    private function notify(\Closure $event): void
    {
        if ($this->notifying) {
            return;
        }

        $this->notifying = true;
        try {
            $event();
        } catch (\Throwable) {
            // A broken observer must not interrupt invalidation of subsequent regions.
        } finally {
            $this->notifying = false;
        }
    }
}
