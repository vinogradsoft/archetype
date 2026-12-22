<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class L2CacheRuntime implements L2CacheApi
{
    /** @var array<array-key, L2CacheApi> */
    private array $caches;

    /**
     * @param array<array-key, L2CacheApi> $caches
     */
    public function __construct(
        array $caches,
        private readonly ?L2CacheFactory $cacheFactory = null,
        private readonly ?StatisticsCacheLogger $statisticsLogger = null
    ) {
        $normalized = [];
        foreach ($caches as $name => $cache) {
            $cacheName = trim((string)$name);
            if ($cacheName === '') {
                throw new \RuntimeException('L2 cache runtime name must not be empty.');
            }
            $normalized[$cacheName] = $cache;
        }

        if ($normalized === []) {
            throw new \RuntimeException('L2 cache runtime must contain at least one cache API.');
        }

        ksort($normalized);
        $this->caches = $normalized;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(strval(...), array_keys($this->caches));
    }

    /**
     * @return array<array-key, L2CacheApi>
     */
    public function caches(): array
    {
        return $this->caches;
    }

    public function cache(string $name): L2CacheApi
    {
        $cacheName = trim($name);
        if ($cacheName === '' || !isset($this->caches[$cacheName])) {
            throw new \RuntimeException("Unknown L2 cache runtime entry '{$name}'.");
        }

        return $this->caches[$cacheName];
    }

    /**
     * @param list<string>|null $names
     */
    public function subset(?array $names = null): self
    {
        if ($names === null || $names === []) {
            return $this;
        }

        $selected = [];
        foreach ($names as $name) {
            $selected[$name] = $this->cache($name);
        }

        return new self($selected, $this->cacheFactory, $this->statisticsLogger);
    }

    public function cacheFactory(): ?L2CacheFactory
    {
        return $this->cacheFactory;
    }

    public function statisticsLogger(): ?StatisticsCacheLogger
    {
        return $this->statisticsLogger;
    }

    public function containsEntity(string $type, array|int|string $id): bool
    {
        foreach ($this->caches as $cache) {
            if ($cache->containsEntity($type, $id)) {
                return true;
            }
        }

        return false;
    }

    public function evictEntity(string $type, array|int|string $id): void
    {
        foreach ($this->caches as $cache) {
            $cache->evictEntity($type, $id);
        }
    }

    public function evictEntityRegion(string $type): void
    {
        foreach ($this->caches as $cache) {
            $cache->evictEntityRegion($type);
        }
    }

    public function entityCacheRegions(): array
    {
        return $this->regions(static fn(L2CacheApi $cache): array => $cache->entityCacheRegions());
    }

    public function containsCollection(string $relationId, array $params): bool
    {
        foreach ($this->caches as $cache) {
            if ($cache->containsCollection($relationId, $params)) {
                return true;
            }
        }

        return false;
    }

    public function evictCollection(string $relationId, array $params): void
    {
        foreach ($this->caches as $cache) {
            $cache->evictCollection($relationId, $params);
        }
    }

    public function evictCollectionRegion(string $relationId): void
    {
        foreach ($this->caches as $cache) {
            $cache->evictCollectionRegion($relationId);
        }
    }

    public function collectionCacheRegions(): array
    {
        return $this->regions(static fn(L2CacheApi $cache): array => $cache->collectionCacheRegions());
    }

    public function queryCacheRegions(): array
    {
        return $this->regions(static fn(L2CacheApi $cache): array => $cache->queryCacheRegions());
    }

    /**
     * @param callable(L2CacheApi): list<string> $declared
     * @return list<string>
     */
    private function regions(callable $declared): array
    {
        $regions = [];
        foreach ($this->caches as $cache) {
            foreach ($declared($cache) as $region) {
                $name = RegionKeySpace::declaredName($region);
                if ($name !== null) {
                    $regions[$name] = $name;
                }
            }
        }
        sort($regions, SORT_STRING);
        return $regions;
    }

    public function evictQueryRegions(?array $regions = null): void
    {
        foreach ($this->caches as $cache) {
            $cache->evictQueryRegions($regions);
        }
    }

    public function evictAllRegions(): void
    {
        foreach ($this->caches as $cache) {
            $cache->evictAllRegions();
        }
    }
}
