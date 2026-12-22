<?php
declare(strict_types=1);

namespace Archetype\Cache;

/** @phpstan-type Counters array{hits:int, misses:int, puts:int, evictions:int, regionEvictions:int} */
final class StatisticsCacheLogger implements L2CacheLogger
{
    /** @internal */
    public const array EMPTY_COUNTS = [
        'hits' => 0, 'misses' => 0, 'puts' => 0, 'evictions' => 0, 'regionEvictions' => 0,
    ];

    /** @var Counters */
    private array $totals = self::EMPTY_COUNTS;
    /** @var array<array-key, Counters> */
    private array $regions = [];

    public function hit(string $regionName, string $key): void
    {
        $this->record($regionName, 'hits');
    }

    public function miss(string $regionName, string $key): void
    {
        $this->record($regionName, 'misses');
    }

    public function put(string $regionName, string $key): void
    {
        $this->record($regionName, 'puts');
    }

    public function evict(string $regionName, string $key): void
    {
        $this->record($regionName, 'evictions');
    }

    public function evictRegion(string $regionName): void
    {
        $this->record($regionName, 'regionEvictions');
    }

    /** @return Counters */
    public function summary(): array
    {
        return $this->totals;
    }

    /** @return Counters */
    public function regionSummary(string $regionName): array
    {
        return $this->regions[RegionKeySpace::requireName($regionName)] ?? self::EMPTY_COUNTS;
    }

    /** @return array<array-key, Counters> */
    public function allRegionSummaries(): array
    {
        return $this->regions;
    }

    /** @param key-of<self::EMPTY_COUNTS> $counter */
    private function record(string $regionName, string $counter): void
    {
        // Only validated names enter this map. Repeated events usually hit it directly.
        if (!isset($this->regions[$regionName])) {
            $regionName = RegionKeySpace::requireName($regionName);
            $this->regions[$regionName] ??= self::EMPTY_COUNTS;
        }
        $this->regions[$regionName][$counter]++;
        $this->totals[$counter]++;
    }
}
