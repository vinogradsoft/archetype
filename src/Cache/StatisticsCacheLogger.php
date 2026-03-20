<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class StatisticsCacheLogger implements L2CacheLogger
{
    private int $hits = 0;
    private int $misses = 0;
    private int $puts = 0;
    private int $evictions = 0;
    private int $regionEvictions = 0;

    /** @var array<string, array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int}> */
    private array $regions = [];

    public function hit(string $regionName, string $key): void
    {
        $this->hits++;
        $this->region($regionName)['hits']++;
    }

    public function miss(string $regionName, string $key): void
    {
        $this->misses++;
        $this->region($regionName)['misses']++;
    }

    public function put(string $regionName, string $key): void
    {
        $this->puts++;
        $this->region($regionName)['puts']++;
    }

    public function evict(string $regionName, string $key): void
    {
        $this->evictions++;
        $this->region($regionName)['evictions']++;
    }

    public function evictRegion(string $regionName): void
    {
        $this->regionEvictions++;
        $this->region($regionName)['regionEvictions']++;
    }

    /**
     * @return array{
     *   hits:int,
     *   misses:int,
     *   puts:int,
     *   evictions:int,
     *   regionEvictions:int
     * }
     */
    public function summary(): array
    {
        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'puts' => $this->puts,
            'evictions' => $this->evictions,
            'regionEvictions' => $this->regionEvictions,
        ];
    }

    /**
     * @return array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int}
     */
    public function regionSummary(string $regionName): array
    {
        return $this->regions[$this->normalizeRegionName($regionName)] ?? [
            'hits' => 0,
            'misses' => 0,
            'puts' => 0,
            'evictions' => 0,
            'regionEvictions' => 0,
        ];
    }

    /**
     * @return array<string, array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int}>
     */
    public function allRegionSummaries(): array
    {
        return $this->regions;
    }

    /**
     * @return array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int}
     */
    private function &region(string $regionName): array
    {
        $name = $this->normalizeRegionName($regionName);
        if (!isset($this->regions[$name])) {
            $this->regions[$name] = [
                'hits' => 0,
                'misses' => 0,
                'puts' => 0,
                'evictions' => 0,
                'regionEvictions' => 0,
            ];
        }
        return $this->regions[$name];
    }

    private function normalizeRegionName(string $regionName): string
    {
        $name = trim($regionName);
        if ($name === '') {
            throw new \RuntimeException('Region name must not be empty.');
        }
        return $name;
    }
}
