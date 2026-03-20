<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\ConcurrentRegion;
use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\MemcachedL2CacheFactory;
use Archetype\Cache\RedisL2CacheFactory;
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
