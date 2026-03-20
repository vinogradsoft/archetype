<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\L2CacheApi;
use Archetype\Cache\L2CacheDiagnostics;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\Region;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Cache\TimestampRegion;
use PHPUnit\Framework\TestCase;

final class L2CacheDiagnosticsTest extends TestCase
{
    public function testSummaryMergesDeclaredRegionsWithStatsAndLifetimes(): void
    {
        $cacheApi = new class () implements L2CacheApi {
            public function containsEntity(string $type, array|int|string $id): bool
            {
                return false;
            }

            public function evictEntity(string $type, array|int|string $id): void
            {
            }

            public function evictEntityRegion(string $type): void
            {
            }

            public function entityCacheRegions(): array
            {
                return ['users.entity', 'shared.region'];
            }

            public function containsCollection(string $relationId, array $params): bool
            {
                return false;
            }

            public function evictCollection(string $relationId, array $params): void
            {
            }

            public function evictCollectionRegion(string $relationId): void
            {
            }

            public function collectionCacheRegions(): array
            {
                return ['posts.comments', 'shared.region'];
            }

            public function queryCacheRegions(): array
            {
                return ['users.list'];
            }

            public function evictQueryRegions(?array $regions = null): void
            {
            }

            public function evictAllRegions(): void
            {
            }
        };

        $region = new class () implements Region {
            public function getName(): string
            {
                return 'memory';
            }

            public function get(string $key): mixed
            {
                return null;
            }

            public function put(string $key, mixed $value, int $lifetime): void
            {
            }

            public function evict(string $key): void
            {
            }

            public function evictAll(): void
            {
            }
        };

        $timestampRegion = new class () implements TimestampRegion {
            public function getName(): string
            {
                return 'timestamps';
            }

            public function get(string $key): mixed
            {
                return null;
            }

            public function put(string $key, mixed $value, int $lifetime): void
            {
            }

            public function evict(string $key): void
            {
            }

            public function evictAll(): void
            {
            }

            public function getTimestamp(string $key): ?int
            {
                return null;
            }

            public function update(string $key): void
            {
            }
        };

        $factory = new class (new RegionsConfiguration(30, ['users.entity' => 60, 'users.list' => 15]), $region, $timestampRegion) implements L2CacheFactory {
            public function __construct(
                private readonly RegionsConfiguration $config,
                private readonly Region $region,
                private readonly TimestampRegion $timestampRegion
            ) {}

            public function getRegionsConfiguration(): RegionsConfiguration
            {
                return $this->config;
            }

            public function getEntityRegion(string $regionName): Region
            {
                return $this->region;
            }

            public function getCollectionRegion(string $regionName): Region
            {
                return $this->region;
            }

            public function getQueryRegion(string $regionName): Region
            {
                return $this->region;
            }

            public function getTimestampRegion(string $regionName = 'timestamps'): TimestampRegion
            {
                return $this->timestampRegion;
            }
        };

        $logger = new StatisticsCacheLogger();
        $logger->hit('users.entity', 'u:1');
        $logger->miss('users.entity', 'u:2');
        $logger->put('users.entity', 'u:1');
        $logger->hit('shared.region', 's:1');
        $logger->miss('users.list', 'q:1');
        $logger->evictRegion('users.list');

        $diagnostics = new L2CacheDiagnostics($cacheApi, $factory, $logger);
        $summary = $diagnostics->summary();

        $this->assertSame(['defaultLifetime' => 30], $summary['configuration']);
        $this->assertSame(
            [
                'hits' => 2,
                'misses' => 2,
                'puts' => 1,
                'evictions' => 0,
                'regionEvictions' => 1,
                'hitRate' => 0.5,
            ],
            $summary['totals']
        );

        $this->assertSame(
            [
                'kinds' => ['collection'],
                'lifetime' => 30,
                'explicitLifetime' => false,
                'hits' => 0,
                'misses' => 0,
                'puts' => 0,
                'evictions' => 0,
                'regionEvictions' => 0,
                'hitRate' => 0.0,
            ],
            $summary['regions']['posts.comments']
        );

        $this->assertSame(
            [
                'kinds' => ['collection', 'entity'],
                'lifetime' => 30,
                'explicitLifetime' => false,
                'hits' => 1,
                'misses' => 0,
                'puts' => 0,
                'evictions' => 0,
                'regionEvictions' => 0,
                'hitRate' => 1.0,
            ],
            $summary['regions']['shared.region']
        );

        $this->assertSame(
            [
                'kinds' => ['entity'],
                'lifetime' => 60,
                'explicitLifetime' => true,
                'hits' => 1,
                'misses' => 1,
                'puts' => 1,
                'evictions' => 0,
                'regionEvictions' => 0,
                'hitRate' => 0.5,
            ],
            $summary['regions']['users.entity']
        );

        $this->assertSame(
            [
                'kinds' => ['query'],
                'lifetime' => 15,
                'explicitLifetime' => true,
                'hits' => 0,
                'misses' => 1,
                'puts' => 0,
                'evictions' => 0,
                'regionEvictions' => 1,
                'hitRate' => 0.0,
            ],
            $summary['regions']['users.list']
        );
    }
}
