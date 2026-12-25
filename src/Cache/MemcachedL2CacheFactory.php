<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class MemcachedL2CacheFactory implements L2CacheFactory
{
    /** @var array<string, ConcurrentRegion> */
    private array $entityRegions = [];

    /** @var array<string, ConcurrentRegion> */
    private array $collectionRegions = [];

    /** @var array<string, Region> */
    private array $queryRegions = [];

    private ?QueryRevisions $queryRevisions = null;

    public function __construct(
        private readonly MemcachedMetaClient $memcached,
        private readonly RegionsConfiguration $configuration,
        private readonly string $namespace,
        private readonly int $lockLifetime = 5,
        private readonly int $lockWaitTimeoutMs = 1000,
        private readonly int $lockRetryDelayUs = 1000,
        private readonly ?string $queryRevisionDirectory = null,
    ) {
        RegionKeySpace::requireNamespace($namespace);
    }

    #[\Override]
    public function getRegionsConfiguration(): RegionsConfiguration
    {
        return $this->configuration;
    }

    #[\Override]
    public function getEntityRegion(string $regionName): Region
    {
        return $this->entityRegions[$regionName] ??= new MemcachedConcurrentRegion(
            $this->memcached,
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
        return $this->collectionRegions[$regionName] ??= new MemcachedConcurrentRegion(
            $this->memcached,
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
        return $this->queryRegions[$regionName] ??= new MemcachedRegion(
            $this->memcached,
            $regionName,
            'query',
            $this->namespace
        );
    }

    #[\Override]
    public function getQueryRevisions(): QueryRevisions
    {
        return $this->queryRevisions ??= new FileQueryRevisions(
            $this->queryRevisionDirectory ?? throw new \LogicException('Shared query caching requires queryRevisionDirectory.'),
            $this->namespace,
        );
    }
}
