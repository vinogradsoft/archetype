<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface CachedCollectionPersister
{
    public function getRegionName(): string;

    public function load(string $key): ?array;

    public function store(string $key, array $entry, int $lifetime): void;

    public function evict(string $key): void;

    public function evictRegion(): void;
}
