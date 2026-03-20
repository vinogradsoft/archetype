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
     *   regions: array<string, array{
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

        ksort($regionKinds);

        $regions = [];
        foreach ($regionKinds as $region => $kinds) {
            sort($kinds, SORT_STRING);
            $stats = $this->statistics?->regionSummary($region) ?? $this->zeroStats();
            $regions[$region] = [
                'kinds' => $kinds,
                'lifetime' => $config?->getLifetime($region) ?? 0,
                'explicitLifetime' => $config?->hasLifetime($region) ?? false,
                'hits' => $stats['hits'],
                'misses' => $stats['misses'],
                'puts' => $stats['puts'],
                'evictions' => $stats['evictions'],
                'regionEvictions' => $stats['regionEvictions'],
                'hitRate' => $this->hitRate($stats['hits'], $stats['misses']),
            ];
        }

        $totals = $this->statistics?->summary() ?? $this->zeroStats();

        return [
            'configuration' => [
                'defaultLifetime' => $config?->getDefaultLifetime() ?? 0,
            ],
            'totals' => [
                'hits' => $totals['hits'],
                'misses' => $totals['misses'],
                'puts' => $totals['puts'],
                'evictions' => $totals['evictions'],
                'regionEvictions' => $totals['regionEvictions'],
                'hitRate' => $this->hitRate($totals['hits'], $totals['misses']),
            ],
            'regions' => $regions,
        ];
    }

    /**
     * @param array<string, list<string>> $regionKinds
     */
    private function appendRegionKind(array &$regionKinds, string $regionName, ?string $kind): void
    {
        $name = trim($regionName);
        if ($name === '') {
            return;
        }

        if (!isset($regionKinds[$name])) {
            $regionKinds[$name] = [];
        }
        if ($kind !== null && !in_array($kind, $regionKinds[$name], true)) {
            $regionKinds[$name][] = $kind;
        }
    }

    /**
     * @return array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int}
     */
    private function zeroStats(): array
    {
        return [
            'hits' => 0,
            'misses' => 0,
            'puts' => 0,
            'evictions' => 0,
            'regionEvictions' => 0,
        ];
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
