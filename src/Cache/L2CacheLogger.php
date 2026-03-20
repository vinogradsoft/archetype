<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface L2CacheLogger
{
    public function hit(string $regionName, string $key): void;

    public function miss(string $regionName, string $key): void;

    public function put(string $regionName, string $key): void;

    public function evict(string $regionName, string $key): void;

    public function evictRegion(string $regionName): void;
}
