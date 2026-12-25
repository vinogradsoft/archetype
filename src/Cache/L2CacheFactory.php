<?php
declare(strict_types=1);

namespace Archetype\Cache;

/**
 * Scope all regions, locks and revisions to the same data source and visibility.
 * Custom factories sharing storage must require an explicit scope at construction.
 */
interface L2CacheFactory
{
    public function getRegionsConfiguration(): RegionsConfiguration;

    public function getEntityRegion(string $regionName): Region;

    public function getCollectionRegion(string $regionName): Region;

    public function getQueryRegion(string $regionName): Region;

    public function getQueryRevisions(): QueryRevisions;
}
