<?php
declare(strict_types=1);

namespace Archetype\Cache;

abstract class AbstractCachedCollectionPersister implements CachedCollectionPersister
{
    public function __construct(
        protected readonly Region $region,
        protected readonly ?L2CacheLogger $logger = null
    ) {
    }

    #[\Override]
    public function getRegionName(): string
    {
        return $this->region->getName();
    }

    #[\Override]
    public function load(string $key): ?array
    {
        $entry = $this->region->get($key);
        if (!is_array($entry)) {
            $this->logger?->miss($this->region->getName(), $key);
            return null;
        }

        $this->logger?->hit($this->region->getName(), $key);
        return $entry;
    }

    #[\Override]
    public function store(string $key, array $entry, int $lifetime): void
    {
        if ($lifetime < 0) {
            throw new \RuntimeException('Collection cache lifetime must be >= 0.');
        }
        $this->region->put($key, $entry, $lifetime);
        $this->logger?->put($this->region->getName(), $key);
    }

    #[\Override]
    public function evict(string $key): void
    {
        $this->region->evict($key);
        $this->logger?->evict($this->region->getName(), $key);
    }

    #[\Override]
    public function evictRegion(): void
    {
        $this->region->evictAll();
        $this->logger?->evictRegion($this->region->getName());
    }
}
