<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\Lock;
use Archetype\Cache\NonStrictReadWriteCachedCollectionPersister;
use Archetype\Cache\ReadOnlyCachedCollectionPersister;
use Archetype\Cache\ReadWriteCachedCollectionPersister;
use Archetype\Cache\Region;
use Archetype\Cache\StatisticsCacheLogger;
use PHPUnit\Framework\TestCase;

final class CachedCollectionPersisterTest extends TestCase
{
    public function testNonStrictPersisterTracksHitsMissesPutsAndEvictions(): void
    {
        $region = new CollectionMemoryRegion('posts.comments');
        $logger = new StatisticsCacheLogger();
        $persister = new NonStrictReadWriteCachedCollectionPersister($region, $logger);

        $this->assertNull($persister->load('post:1.comments'));

        $entry = ['ids' => [11, 12, 13], 'meta' => ['owner' => 1]];
        $persister->store('post:1.comments', $entry, 45);
        $this->assertSame($entry, $persister->load('post:1.comments'));
        $persister->evict('post:1.comments');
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
        $region = new CollectionMemoryRegion('posts.comments');
        $persister = new ReadOnlyCachedCollectionPersister($region);

        $persister->store('post:1.comments', ['ids' => [1, 2]], 30);
        $persister->store('post:1.comments', ['ids' => [1, 2]], 30);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('READ_ONLY collection cache entry');
        $persister->store('post:1.comments', ['ids' => [1, 3]], 30);
    }

    public function testReadWritePersisterUsesRegionLocks(): void
    {
        $region = new ConcurrentCollectionMemoryRegion('posts.comments');
        $persister = new ReadWriteCachedCollectionPersister($region);

        $persister->store('post:1.comments', ['ids' => [1]], 30);
        $persister->evict('post:1.comments');

        $this->assertSame(['post:1.comments', 'post:1.comments'], $region->lockCalls);
        $this->assertCount(2, $region->unlockCalls);
        $this->assertSame('post:1.comments', $region->unlockCalls[0]['key']);
        $this->assertSame('post:1.comments', $region->unlockCalls[1]['key']);
    }

    public function testNegativeLifetimeIsRejected(): void
    {
        $region = new CollectionMemoryRegion('posts.comments');
        $persister = new NonStrictReadWriteCachedCollectionPersister($region);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Collection cache lifetime must be >= 0.');
        $persister->store('post:1.comments', ['ids' => [1]], -1);
    }
}

class CollectionMemoryRegion implements Region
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

final class ConcurrentCollectionMemoryRegion extends CollectionMemoryRegion implements ConcurrentRegion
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
