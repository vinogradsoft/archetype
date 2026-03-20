<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ArrayL2CacheFactory implements L2CacheFactory
{
    /** @var array<string, ConcurrentRegion> */
    private array $entityRegions = [];

    /** @var array<string, ConcurrentRegion> */
    private array $collectionRegions = [];

    /** @var array<string, Region> */
    private array $queryRegions = [];

    /** @var array<string, TimestampRegion> */
    private array $timestampRegions = [];

    private readonly ArrayCacheStore $store;

    public function __construct(
        private readonly RegionsConfiguration $configuration,
        private readonly string $namespace = 'archetype:l2',
        ?ArrayCacheStore $store = null,
        private readonly int $lockLifetime = 5,
        private readonly int $lockWaitTimeoutMs = 1000,
        private readonly int $lockRetryDelayUs = 1000
    ) {
        $this->store = $store ?? new ArrayCacheStore();
    }

    #[\Override]
    public function getRegionsConfiguration(): RegionsConfiguration
    {
        return $this->configuration;
    }

    #[\Override]
    public function getEntityRegion(string $regionName): Region
    {
        return $this->entityRegions[$regionName] ??= new ArrayConcurrentRegion(
            $this->store,
            $regionName,
            'entity',
            $this->namespace,
            $this->lockLifetime,
            $this->lockWaitTimeoutMs,
            $this->lockRetryDelayUs
        );
    }

    #[\Override]
    public function getCollectionRegion(string $regionName): Region
    {
        return $this->collectionRegions[$regionName] ??= new ArrayConcurrentRegion(
            $this->store,
            $regionName,
            'collection',
            $this->namespace,
            $this->lockLifetime,
            $this->lockWaitTimeoutMs,
            $this->lockRetryDelayUs
        );
    }

    #[\Override]
    public function getQueryRegion(string $regionName): Region
    {
        return $this->queryRegions[$regionName] ??= new ArrayRegion(
            $this->store,
            $regionName,
            'query',
            $this->namespace
        );
    }

    #[\Override]
    public function getTimestampRegion(string $regionName = 'timestamps'): TimestampRegion
    {
        return $this->timestampRegions[$regionName] ??= new ArrayTimestampRegion(
            $this->store,
            $regionName,
            'timestamp',
            $this->namespace
        );
    }
}
