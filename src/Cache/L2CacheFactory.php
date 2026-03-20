<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface L2CacheFactory
{
    public function getRegionsConfiguration(): RegionsConfiguration;

    public function getEntityRegion(string $regionName): Region;

    public function getCollectionRegion(string $regionName): Region;

    public function getQueryRegion(string $regionName): Region;

    public function getTimestampRegion(string $regionName = 'timestamps'): TimestampRegion;
}
