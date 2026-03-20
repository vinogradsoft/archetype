<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\Lock;
use Archetype\Cache\NonStrictReadWriteCachedEntityPersister;
use Archetype\Cache\ReadOnlyCachedEntityPersister;
use Archetype\Cache\ReadWriteCachedEntityPersister;
use Archetype\Cache\Region;
use Archetype\Cache\StatisticsCacheLogger;
use PHPUnit\Framework\TestCase;

final class CachedEntityPersisterTest extends TestCase
{
    public function testNonStrictPersisterTracksHitsMissesPutsAndEvictions(): void
    {
        $region = new MemoryRegion('users.entity');
        $logger = new StatisticsCacheLogger();
        $persister = new NonStrictReadWriteCachedEntityPersister($region, $logger);

        $this->assertNull($persister->load('u:1'));

        $entry = ['id' => 1, 'name' => 'Alice'];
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

    public function testReadOnlyPersisterRejectsEntryReplacement(): void
    {
        $region = new MemoryRegion('users.entity');
        $persister = new ReadOnlyCachedEntityPersister($region);

        $persister->store('u:1', ['id' => 1, 'name' => 'Alice'], 30);
        $persister->store('u:1', ['id' => 1, 'name' => 'Alice'], 30);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('READ_ONLY entity cache entry');
        $persister->store('u:1', ['id' => 1, 'name' => 'Bob'], 30);
    }

    public function testReadWritePersisterUsesRegionLocks(): void
    {
        $region = new ConcurrentMemoryRegion('users.entity');
        $persister = new ReadWriteCachedEntityPersister($region);

        $persister->store('u:1', ['id' => 1], 30);
        $persister->evict('u:1');

        $this->assertSame(['u:1', 'u:1'], $region->lockCalls);
        $this->assertCount(2, $region->unlockCalls);
        $this->assertSame('u:1', $region->unlockCalls[0]['key']);
        $this->assertSame('u:1', $region->unlockCalls[1]['key']);
    }

    public function testNegativeLifetimeIsRejected(): void
    {
        $region = new MemoryRegion('users.entity');
        $persister = new NonStrictReadWriteCachedEntityPersister($region);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Entity cache lifetime must be >= 0.');
        $persister->store('u:1', ['id' => 1], -1);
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
