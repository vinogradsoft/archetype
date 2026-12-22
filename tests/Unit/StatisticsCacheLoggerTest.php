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

    public function testRepeatedAliasesUpdateTheSameRegionWithoutChangingAnEarlierSnapshot(): void
    {
        $logger = new StatisticsCacheLogger();
        $logger->put(' 0 ', 'first');
        $snapshot = $logger->allRegionSummaries();
        $logger->hit('0', 'first');
        $logger->miss("0\t", 'second');
        $logger->put(' 0 ', 'second');
        self::assertSame(1, $snapshot[0]['puts']);
        self::assertSame(0, $snapshot[0]['hits']);
        self::assertSame([
            'hits' => 1, 'misses' => 1, 'puts' => 2, 'evictions' => 0, 'regionEvictions' => 0,
        ], $logger->summary());
        self::assertSame([0 => $logger->summary()], $logger->allRegionSummaries());
    }

    public function testRejectedEventsDoNotIncrementTheTotals(): void
    {
        $logger = new StatisticsCacheLogger();
        $logger->hit('0', 'k');
        $expected = $logger->summary();
        foreach (['hit', 'miss', 'put', 'evict', 'evictRegion'] as $event) {
            try {
                $event === 'evictRegion' ? $logger->evictRegion(' ') : $logger->$event(' ', 'k');
                self::fail("Accepted empty region for {$event}");
            } catch (\RuntimeException $error) {
                self::assertSame('Region name must not be empty.', $error->getMessage());
            }
        }
        self::assertSame($expected, $logger->summary());
        self::assertSame(['0' => $expected], $logger->allRegionSummaries());
    }
}
