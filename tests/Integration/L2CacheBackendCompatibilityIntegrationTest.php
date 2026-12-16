<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayCacheStore;
use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\MemcachedL2CacheFactory;
use Archetype\Cache\RedisL2CacheFactory;
use Archetype\Cache\RegionKeySpace;
use Archetype\Cache\RegionsConfiguration;
use PHPUnit\Framework\TestCase;

final class L2CacheBackendCompatibilityIntegrationTest extends TestCase
{
    public function testArrayBackendImplementsCanonicalRegionSemantics(): void
    {
        $factory = new ArrayL2CacheFactory(
            new RegionsConfiguration(45),
            $this->namespace('array'),
            lockLifetime: 5,
            lockWaitTimeoutMs: 15,
            lockRetryDelayUs: 200
        );

        $this->assertCanonicalBackendSemantics($factory);
    }

    public function testSharingAnArrayStorePreservesRegionIsolationAndLockOwnership(): void
    {
        $store = new ArrayCacheStore();
        $config = new RegionsConfiguration();
        $a = new ArrayL2CacheFactory($config, 'first', $store, lockWaitTimeoutMs: 0);
        $b = new ArrayL2CacheFactory($config, 'first', $store, lockWaitTimeoutMs: 0);
        $other = new ArrayL2CacheFactory($config, 'second', $store, lockWaitTimeoutMs: 0);
        $writer = $a->getEntityRegion('items');
        $reader = $b->getEntityRegion('items');
        $isolated = $other->getEntityRegion('items');
        $writer->put('01', 'first', 0);
        $writer->put('1', 'another', 0);
        $isolated->put('01', 'second', 0);
        self::assertSame('first', $reader->get('01'));
        self::assertSame('another', $reader->get('1'));
        $old = $writer->lock('01');
        $reader->evictAll();
        self::assertNull($writer->get('01'));
        self::assertSame('second', $isolated->get('01'));
        $new = $reader->lock('01');
        $writer->unlock('01', $old);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Failed to acquire cache lock');
            $writer->lock('01');
        } finally {
            $reader->unlock('01', $new);
        }
    }

    public function testRedisBackendImplementsCanonicalRegionSemantics(): void
    {
        $factory = new RedisL2CacheFactory(
            $this->connectRedis(),
            new RegionsConfiguration(45),
            $this->namespace('redis'),
            lockLifetime: 5,
            lockWaitTimeoutMs: 15,
            lockRetryDelayUs: 200
        );

        $this->assertCanonicalBackendSemantics($factory);
    }

    public function testMemcachedBackendImplementsCanonicalRegionSemantics(): void
    {
        $factory = new MemcachedL2CacheFactory(
            $this->connectMemcached(),
            new RegionsConfiguration(45),
            $this->namespace('memcached'),
            lockLifetime: 5,
            lockWaitTimeoutMs: 15,
            lockRetryDelayUs: 200
        );

        $this->assertCanonicalBackendSemantics($factory);
    }

    public function testLostRedisVersionCannotReviveAnEvictedEntry(): void
    {
        $backend = $this->connectRedis();
        $namespace = $this->namespace('redis-version');
        $factory = new RedisL2CacheFactory($backend, new RegionsConfiguration(), $namespace);
        $this->assertNoResurrection($factory, $namespace, $backend->del(...));
    }

    public function testLostMemcachedVersionCannotReviveAnEvictedEntry(): void
    {
        $backend = $this->connectMemcached();
        $namespace = $this->namespace('memcached-version');
        $factory = new MemcachedL2CacheFactory($backend, new RegionsConfiguration(), $namespace);
        $this->assertNoResurrection($factory, $namespace, $backend->delete(...));
    }

    private function assertNoResurrection(L2CacheFactory $factory, string $namespace, callable $drop): void
    {
        $version = (new RegionKeySpace('query', 'history', $namespace))->versionKey();
        $region = $factory->getQueryRegion('history');
        try {
            $region->put('id', 'obsolete', 30);
            self::assertSame('obsolete', $region->get('id'));
            $region->evictAll();
            self::assertNull($region->get('id'));
            self::assertTrue((bool) $drop($version));
            self::assertNull($region->get('id'));

            $region->put('id', 'another revision', 30);
            self::assertTrue((bool) $drop($version));
            $region->evictAll();
            self::assertNull($region->get('id'));
        } finally {
            $drop($version);
        }
    }

    public function testLongMemcachedLifetimeIsRelativeForEntriesAndLocks(): void
    {
        $backend = $this->connectMemcached();
        $namespace = $this->namespace('memcached-long-ttl');
        $factory = new MemcachedL2CacheFactory(
            $backend, new RegionsConfiguration(), $namespace, lockLifetime: 31 * 86400, lockWaitTimeoutMs: 0,
        );
        $region = $factory->getEntityRegion('long');
        $space = new RegionKeySpace('entity', 'long', $namespace);
        try {
            foreach ([30 * 86400, 30 * 86400 + 1, 365 * 86400] as $ttl) {
                $region->put('item', $ttl, $ttl);
                self::assertSame($ttl, $region->get('item'));
            }
            $lock = $region->lock('item');
            try {
                [$version] = explode(':', $lock->getValue());
                self::assertSame($lock->getValue(), $backend->get($space->lockKey($version, 'item')));
            } finally {
                $region->unlock('item', $lock);
            }
        } finally {
            $region->evict('item');
            $backend->delete($space->versionKey());
        }
    }

    private function assertCanonicalBackendSemantics(L2CacheFactory $factory): void
    {
        $this->assertSame(45, $factory->getRegionsConfiguration()->getDefaultLifetime());

        $entity = $factory->getEntityRegion('shared');
        $this->assertSame($entity, $factory->getEntityRegion('shared'));
        $this->assertInstanceOf(ConcurrentRegion::class, $entity);

        $collection = $factory->getCollectionRegion('shared');
        $this->assertSame($collection, $factory->getCollectionRegion('shared'));
        $this->assertInstanceOf(ConcurrentRegion::class, $collection);

        $query = $factory->getQueryRegion('shared');
        $this->assertSame($query, $factory->getQueryRegion('shared'));

        $timestamps = $factory->getTimestampRegion('shared');
        $this->assertSame($timestamps, $factory->getTimestampRegion('shared'));

        $entityValue = ['kind' => 'entity', 'id' => 1];
        $collectionValue = ['kind' => 'collection', 'ids' => [10, 11]];
        $queryValue = ['kind' => 'query', 'sql' => 'select 1'];

        $entity->put('same-key', $entityValue, 30);
        $collection->put('same-key', $collectionValue, 30);
        $query->put('same-key', $queryValue, 30);
        $timestamps->update('posts');

        $this->assertSame($entityValue, $entity->get('same-key'));
        $this->assertSame($collectionValue, $collection->get('same-key'));
        $this->assertSame($queryValue, $query->get('same-key'));
        $this->assertIsInt($timestamps->getTimestamp('posts'));
        $stamps = [];
        for ($i = 0; $i < 5; $i++) {
            $timestamps->update('posts');
            $stamps[] = $timestamps->getTimestamp('posts');
        }
        $this->assertCount(5, array_unique($stamps));

        $entity->evictAll();

        $this->assertNull($entity->get('same-key'));
        $this->assertSame($collectionValue, $collection->get('same-key'));
        $this->assertSame($queryValue, $query->get('same-key'));
        $this->assertIsInt($timestamps->getTimestamp('posts'));

        $query->evictAll();

        $this->assertNull($query->get('same-key'));
        $this->assertSame($collectionValue, $collection->get('same-key'));
        $this->assertIsInt($timestamps->getTimestamp('posts'));

        $collection->evict('same-key');
        $this->assertNull($collection->get('same-key'));

        $this->assertLocking($entity);
        $this->assertLocking($collection);
    }

    private function assertLocking(ConcurrentRegion $region): void
    {
        $lock = $region->lock('lock-key');

        try {
            $region->lock('lock-key');
            $this->fail('Expected second lock acquisition to time out.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Failed to acquire cache lock', $e->getMessage());
        } finally {
            $region->unlock('lock-key', $lock);
        }

        $reacquired = $region->lock('lock-key');
        $region->unlock('lock-key', $reacquired);
    }

    private function connectRedis(): \Redis
    {
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('ext-redis is not available.');
        }

        $redis = new \Redis();
        $host = (string)(getenv('ARCHETYPE_TEST_REDIS_HOST') ?: 'redis');
        $port = (int)(getenv('ARCHETYPE_TEST_REDIS_PORT') ?: 6379);
        $password = getenv('ARCHETYPE_TEST_REDIS_PASS');
        if ($password === false || $password === '') {
            $password = (string)(getenv('REDIS_PASSWORD') ?: 'secret_redis');
        }

        try {
            if ($redis->connect($host, $port, 1.0) !== true) {
                $this->markTestSkipped("Redis backend is not reachable at {$host}:{$port}.");
            }
            if ($password !== '') {
                $redis->auth($password);
            }
            $redis->ping();
        } catch (\Throwable $e) {
            $this->markTestSkipped('Redis backend is not available: ' . $e->getMessage());
        }

        return $redis;
    }

    private function connectMemcached(): \Memcached
    {
        if (!class_exists(\Memcached::class)) {
            $this->markTestSkipped('ext-memcached is not available.');
        }

        $memcached = new \Memcached();
        $host = (string)(getenv('ARCHETYPE_TEST_MEMCACHED_HOST') ?: 'memcached');
        $port = (int)(getenv('ARCHETYPE_TEST_MEMCACHED_PORT') ?: 11211);

        try {
            if ($memcached->addServer($host, $port) !== true) {
                $this->markTestSkipped("Memcached backend is not reachable at {$host}:{$port}.");
            }

            $probeKey = $this->namespace('memcached-probe');
            if ($memcached->set($probeKey, 'ok', 5) !== true) {
                $this->markTestSkipped('Memcached backend is not available: set() probe failed.');
            }

            $value = $memcached->get($probeKey);
            if ($memcached->getResultCode() !== \Memcached::RES_SUCCESS || $value !== 'ok') {
                $this->markTestSkipped('Memcached backend is not available: get() probe failed.');
            }

            $memcached->delete($probeKey);
        } catch (\Throwable $e) {
            $this->markTestSkipped('Memcached backend is not available: ' . $e->getMessage());
        }

        return $memcached;
    }

    private function namespace(string $backend): string
    {
        return 'archetype:test:l2:' . $backend . ':' . bin2hex(random_bytes(6));
    }
}
