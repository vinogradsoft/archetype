<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ArrayL2CacheFactory implements L2CacheFactory
{
    /** @var array<string, ConcurrentRegion> */
    private array $entityRegions = [];

    /** @var array<string, ConcurrentRegion> */
    private array $collectionRegions = [];

    private ?ArrayQueryCache $queries = null;

    private readonly ArrayCacheStore $store;
    private readonly string $namespace;

    public function __construct(
        private readonly RegionsConfiguration $configuration,
        ?string $namespace = null,
        ?ArrayCacheStore $store = null,
        private readonly int $lockLifetime = 5,
        private readonly int $lockWaitTimeoutMs = 1000,
        private readonly int $lockRetryDelayUs = 1000
    ) {
        $this->namespace = $store === null && $namespace === null
            ? 'local'
            : RegionKeySpace::requireNamespace($namespace ?? '');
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
        return $this->getQueryRevisions()->region($regionName);
    }

    #[\Override]
    public function getQueryRevisions(): ArrayQueryCache
    {
        return $this->queries ??= new ArrayQueryCache($this->store, $this->namespace);
    }
}
