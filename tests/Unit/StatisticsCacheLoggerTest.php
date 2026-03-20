<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\StatisticsCacheLogger;
use PHPUnit\Framework\TestCase;

final class StatisticsCacheLoggerTest extends TestCase
{
    public function testSummaryAndRegionStatsAreUpdated(): void
    {
        $logger = new StatisticsCacheLogger();

        $logger->hit('users', 'u:1');
        $logger->hit('users', 'u:2');
        $logger->miss('users', 'u:3');
        $logger->put('users', 'u:1');
        $logger->evict('users', 'u:1');
        $logger->evictRegion('users');
        $logger->miss('orders', 'o:1');

        $this->assertSame(
            [
                'hits' => 2,
                'misses' => 2,
                'puts' => 1,
                'evictions' => 1,
                'regionEvictions' => 1,
            ],
            $logger->summary()
        );

        $this->assertSame(
            [
                'hits' => 2,
                'misses' => 1,
                'puts' => 1,
                'evictions' => 1,
                'regionEvictions' => 1,
            ],
            $logger->regionSummary('users')
        );

        $this->assertSame(
            [
                'hits' => 0,
                'misses' => 1,
                'puts' => 0,
                'evictions' => 0,
                'regionEvictions' => 0,
            ],
            $logger->regionSummary('orders')
        );
    }

    public function testEmptyRegionNameIsRejected(): void
    {
        $logger = new StatisticsCacheLogger();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Region name must not be empty.');
        $logger->hit(' ', 'u:1');
    }
}
