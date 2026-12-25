<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\ArrayCacheStore;
use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\MemcachedL2CacheFactory;
use Archetype\Cache\MemcachedMetaClient;
use Archetype\Cache\RedisL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use PHPUnit\Framework\TestCase;

/** @group security */
final class CacheNamespaceTest extends TestCase
{
    public function testPrivateStoresAreIndependentWithoutConfiguration(): void
    {
        $configuration = new RegionsConfiguration();
        $a = new ArrayL2CacheFactory($configuration);
        $b = new ArrayL2CacheFactory($configuration);
        $a->getQueryRegion('people')->put('1', 'first', 0);
        self::assertNull($b->getQueryRegion('people')->get('1'));
        self::assertSame('first', $a->getQueryRegion('people')->get('1'));
    }

    public function testExternalArrayStoreRequiresANamespace(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('namespace');
        new ArrayL2CacheFactory(new RegionsConfiguration(), store: new ArrayCacheStore());
    }

    public static function sharedFactories(): iterable
    {
        yield 'Memcached' => [MemcachedMetaClient::class, MemcachedL2CacheFactory::class];
        if (class_exists(\Redis::class)) {
            yield 'Redis' => [\Redis::class, RedisL2CacheFactory::class];
        }
    }

    /** @dataProvider sharedFactories */
    public function testSharedFactoryRequiresANamespace(string $client, string $factory): void
    {
        $this->expectException(\ArgumentCountError::class);
        new $factory(new $client(), new RegionsConfiguration());
    }

    public static function blankNamespaces(): iterable
    {
        foreach (['empty' => '', 'spaces' => " \t\n"] as $case => $name) {
            yield "array $case" => [static fn() => new ArrayL2CacheFactory(new RegionsConfiguration(), $name, new ArrayCacheStore())];
            yield "private $case" => [static fn() => new ArrayL2CacheFactory(new RegionsConfiguration(), $name)];
            foreach (self::sharedFactories() as $label => [$client, $factory]) {
                yield "$label $case" => [static fn() => new $factory(new $client(), new RegionsConfiguration(), $name)];
            }
        }
    }

    /** @dataProvider blankNamespaces */
    public function testEmptyNamespaceFailsAtConstruction(\Closure $create): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('namespace');
        $create();
    }
}
