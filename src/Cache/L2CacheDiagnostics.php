<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class L2CacheDiagnostics
{
    public function __construct(
        private readonly L2CacheApi $cacheApi,
        private readonly ?L2CacheFactory $cacheFactory = null,
        private readonly ?StatisticsCacheLogger $statistics = null
    ) {}

    /**
     * @return array{
     *   configuration: array{defaultLifetime:int},
     *   totals: array{
     *     hits:int,
     *     misses:int,
     *     puts:int,
     *     evictions:int,
     *     regionEvictions:int,
     *     hitRate:float
     *   },
     *   regions: array<array-key, array{
     *     kinds:list<string>,
     *     lifetime:int,
     *     explicitLifetime:bool,
     *     hits:int,
     *     misses:int,
     *     puts:int,
     *     evictions:int,
     *     regionEvictions:int,
     *     hitRate:float
     *   }>
     * }
     */
    public function summary(): array
    {
        $config = $this->cacheFactory?->getRegionsConfiguration();
        $regionKinds = [];

        foreach ($this->cacheApi->entityCacheRegions() as $region) {
            $this->appendRegionKind($regionKinds, $region, 'entity');
        }
        foreach ($this->cacheApi->collectionCacheRegions() as $region) {
            $this->appendRegionKind($regionKinds, $region, 'collection');
        }
        foreach ($this->cacheApi->queryCacheRegions() as $region) {
            $this->appendRegionKind($regionKinds, $region, 'query');
        }

        ksort($regionKinds, SORT_STRING);

        $regions = [];
        foreach ($regionKinds as $key => $kinds) {
            $region = (string)$key;
            sort($kinds, SORT_STRING);
            $stats = $this->statistics?->regionSummary($region) ?? StatisticsCacheLogger::EMPTY_COUNTS;
            $regions[$region] = [
                'kinds' => $kinds,
                'lifetime' => $config?->getLifetime($region) ?? 0,
                'explicitLifetime' => $config?->hasLifetime($region) ?? false,
                ...$stats,
                'hitRate' => $this->hitRate($stats['hits'], $stats['misses']),
            ];
        }

        $totals = $this->statistics?->summary() ?? StatisticsCacheLogger::EMPTY_COUNTS;

        return [
            'configuration' => [
                'defaultLifetime' => $config?->getDefaultLifetime() ?? 0,
            ],
            'totals' => [
                ...$totals,
                'hitRate' => $this->hitRate($totals['hits'], $totals['misses']),
            ],
            'regions' => $regions,
        ];
    }

    /**
     * @param array<array-key, list<string>> $regionKinds
     */
    private function appendRegionKind(array &$regionKinds, string $regionName, string $kind): void
    {
        $name = RegionKeySpace::declaredName($regionName);
        if ($name === null) {
            return;
        }

        $regionKinds[$name] ??= [];
        if (!in_array($kind, $regionKinds[$name], true)) {
            $regionKinds[$name][] = $kind;
        }
    }

    private function hitRate(int $hits, int $misses): float
    {
        $total = $hits + $misses;
        if ($total <= 0) {
            return 0.0;
        }

        return $hits / $total;
    }
}
