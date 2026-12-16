<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface L2CacheApi
{
    /**
     * For single-column ids scalar values are accepted; composite ids must be
     * passed as an associative array keyed by canonical id column names.
     *
     * @param array<string, mixed>|int|string $id
     */
    public function containsEntity(string $type, array|int|string $id): bool;

    /**
     * For single-column ids scalar values are accepted; composite ids must be
     * passed as an associative array keyed by canonical id column names.
     *
     * @param array<string, mixed>|int|string $id
     */
    public function evictEntity(string $type, array|int|string $id): void;

    public function evictEntityRegion(string $type): void;

    /**
     * @return list<string>
     */
    public function entityCacheRegions(): array;

    /**
     * Collection params must be keyed by canonical relation select param names.
     *
     * @param array<string, mixed> $params
     */
    public function containsCollection(string $relationId, array $params): bool;

    /**
     * Collection params must be keyed by canonical relation select param names.
     *
     * @param array<string, mixed> $params
     */
    public function evictCollection(string $relationId, array $params): void;

    public function evictCollectionRegion(string $relationId): void;

    /**
     * @return list<string>
     */
    public function collectionCacheRegions(): array;

    /**
     * @return list<string>
     */
    public function queryCacheRegions(): array;

    /**
     * @param list<string>|null $regions
     */
    public function evictQueryRegions(?array $regions = null): void;

    public function evictAllRegions(): void;
}
