<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\Lock;
use Archetype\Cache\RegionPersister;
use Archetype\Cache\Region;
use Archetype\Cache\StatisticsCacheLogger;
use PHPUnit\Framework\TestCase;

final class RegionPersisterTest extends TestCase
{
    /** @dataProvider payloads */
    public function testNonStrictPersisterTracksHitsMissesPutsAndEvictions(array $entry): void
    {
        $region = new MemoryRegion('users.entity');
        $logger = new StatisticsCacheLogger();
        $persister = new RegionPersister($region, 'nonstrict_read_write', $logger);

        $this->assertNull($persister->load('u:1'));

        $persister->store('u:1', $entry, 30);
        $this->assertSame($entry, $persister->load('u:1'));
        $persister->evict('u:1');
        $persister->evictRegion();

        $this->assertSame(
            [
                'hits' => 1,
                'misses' => 1,
                'puts' => 1,
                'evictions' => 1,
                'regionEvictions' => 1,
            ],
            $logger->summary()
        );
    }

    /** @dataProvider payloads */
    public function testReadOnlyPersisterRejectsEntryReplacement(array $entry): void
    {
        $region = new MemoryRegion('users.entity');
        $persister = new RegionPersister($region, 'read_only');

        $persister->store('u:1', $entry, 30);
        $persister->store('u:1', $entry, 30);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('READ_ONLY cache entry');
        $persister->store('u:1', $entry + ['revision' => 2], 30);
    }

    /** @dataProvider payloads */
    public function testReadWritePersisterUsesRegionLocks(array $entry): void
    {
        $region = new ConcurrentMemoryRegion('users.entity');
        $persister = new RegionPersister($region, 'read_write');

        $persister->store('u:1', $entry, 30);
        $persister->evict('u:1');

        $this->assertSame(['u:1', 'u:1'], $region->lockCalls);
        $this->assertCount(2, $region->unlockCalls);
        $this->assertSame('u:1', $region->unlockCalls[0]['key']);
        $this->assertSame('u:1', $region->unlockCalls[1]['key']);
    }

    public function testObserversRunAfterUnlockAndCannotChangeResults(): void
    {
        $region = new ConcurrentMemoryRegion('users.entity');
        $logger = $this->createStub(\Archetype\Cache\L2CacheLogger::class);
        $observed = [];
        foreach (['miss', 'put', 'hit', 'evict', 'evictRegion'] as $event) {
            $logger->method($event)->willReturnCallback(
                static function () use ($event, $region, &$observed): never {
                    $observed[$event] = count($region->lockCalls) - count($region->unlockCalls);
                    throw new \RuntimeException('Sink unavailable');
                },
            );
        }
        $persister = new RegionPersister($region, 'read_write', $logger);
        self::assertNull($persister->load('k'));
        $persister->store('k', ['id' => 1], 0);
        self::assertSame(['id' => 1], $persister->load('k'));
        $persister->evict('k');
        self::assertNull($region->get('k'));
        $persister->evictRegion();
        self::assertSame(['miss' => 0, 'put' => 0, 'hit' => 0, 'evict' => 0, 'evictRegion' => 0], $observed);
    }

    public function testReadWriteRequiresLockSupport(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Cache region 'users' must implement ConcurrentRegion");
        new RegionPersister(new MemoryRegion('users'), 'read_write');
    }

    public function testLoggerCanReadBackAnEntryWithoutRecursing(): void
    {
        $logger = $this->createStub(\Archetype\Cache\L2CacheLogger::class);
        $persister = new RegionPersister(new MemoryRegion('users'), 'read_only', $logger);
        $events = [];
        $logger->method('hit')->willReturnCallback(static function () use (&$events, $persister): void {
            $events[] = 'hit';
            if (count($events) <= 2) {
                $persister->load('a');
            }
        });
        $persister->store('a', ['id' => 1], 0);
        $persister->load('a');
        $persister->load('a');
        self::assertSame(['hit', 'hit'], $events);
    }

    /** @dataProvider payloads */
    public function testInvalidTimeToLiveIsRejectedEvenForIdenticalReadOnlyEntries(array $entry): void
    {
        $persister = new RegionPersister(new MemoryRegion('users'), 'read_only');
        $persister->store('key', $entry, 0);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cache lifetime must be >= 0.');
        $persister->store('key', $entry, -1);
    }

    public function testFailedBackendWriteAlwaysUnlocksAndDoesNotReportSuccess(): void
    {
        $lock = new Lock('lock');
        $region = $this->createMock(ConcurrentRegion::class);
        $region->expects(self::once())->method('lock')->with('key')->willReturn($lock);
        $region->expects(self::once())->method('put')->willThrowException(new \RuntimeException('Storage failure'));
        $region->expects(self::once())->method('unlock')->with('key', $lock);
        $logger = $this->createMock(\Archetype\Cache\L2CacheLogger::class);
        $logger->expects(self::never())->method('put');
        $persister = new RegionPersister($region, 'read_write', $logger);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Storage failure');
        $persister->store('key', ['id' => 1], 0);
    }

    public static function payloads(): iterable
    {
        yield 'entity' => [['row' => ['id' => 1, 'name' => 'Alice']]];
        yield 'collection' => [['ids' => [['id' => 11], ['id' => 12]], 'meta' => ['owner' => 1]]];
    }

    /** @dataProvider payloads */
    public function testNegativeLifetimeIsRejected(array $entry): void
    {
        $region = new MemoryRegion('users.entity');
        $persister = new RegionPersister($region, 'nonstrict_read_write');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cache lifetime must be >= 0.');
        $persister->store('u:1', $entry, -1);
    }
}

class MemoryRegion implements Region
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private readonly string $name)
    {
    }

    #[\Override]
    public function getName(): string
    {
        return $this->name;
    }

    #[\Override]
    public function get(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    #[\Override]
    public function put(string $key, mixed $value, int $lifetime): void
    {
        $this->data[$key] = $value;
    }

    #[\Override]
    public function evict(string $key): void
    {
        unset($this->data[$key]);
    }

    #[\Override]
    public function evictAll(): void
    {
        $this->data = [];
    }
}

final class ConcurrentMemoryRegion extends MemoryRegion implements ConcurrentRegion
{
    /** @var list<string> */
    public array $lockCalls = [];
    /** @var list<array{key:string, lock:Lock}> */
    public array $unlockCalls = [];

    #[\Override]
    public function lock(string $key): Lock
    {
        $this->lockCalls[] = $key;
        return new Lock('lock:' . $key);
    }

    #[\Override]
    public function unlock(string $key, Lock $lock): void
    {
        $this->unlockCalls[] = ['key' => $key, 'lock' => $lock];
    }
}
