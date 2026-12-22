<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheApi;
use Archetype\Cache\L2CacheDiagnostics;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use PHPUnit\Framework\TestCase;

final class L2CacheDiagnosticsTest extends TestCase
{
    public function testDecimalRegionNamesUseTheSameLexicalOrderAsTheRuntime(): void
    {
        $cache = $this->createStub(L2CacheApi::class);
        $cache->method('queryCacheRegions')->willReturn(['2', '10', '0']);
        self::assertSame([0, 10, 2], array_keys((new L2CacheDiagnostics($cache))->summary()['regions']));
    }

    public function testSummaryWithoutFactoryOrStatisticsHasSortedUniqueRegionsAndZeroCounters(): void
    {
        $api = $this->createStub(L2CacheApi::class);
        $api->method('entityCacheRegions')->willReturn([' users ', 'users', '  ']);
        $api->method('collectionCacheRegions')->willReturn(['posts', 'users']);
        $api->method('queryCacheRegions')->willReturn(['0']);
        $summary = (new L2CacheDiagnostics($api))->summary();
        $zeros = [
            'hits' => 0, 'misses' => 0, 'puts' => 0, 'evictions' => 0, 'regionEvictions' => 0, 'hitRate' => 0.0,
        ];
        self::assertSame(['defaultLifetime' => 0], $summary['configuration']);
        self::assertSame($zeros, $summary['totals']);
        self::assertSame([0, 'posts', 'users'], array_keys($summary['regions']));
        self::assertSame([
            'kinds' => ['collection', 'entity'], 'lifetime' => 0, 'explicitLifetime' => false,
        ] + $zeros, $summary['regions']['users']);
        self::assertSame(['query'], $summary['regions']['0']['kinds']);
    }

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

        $factory = new ArrayL2CacheFactory(new RegionsConfiguration(30, ['users.entity' => 60, 'users.list' => 15]));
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
