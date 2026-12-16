<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cache\L2CacheApi;
use Archetype\Cache\L2CacheRuntime;
use PHPUnit\Framework\TestCase;

final class L2CacheRuntimeTest extends TestCase
{
    public function testSubsetUsesTheSameNamesAndInstancesAsDirectLookup(): void
    {
        $orders = $this->createStub(L2CacheApi::class);
        $runtime = new L2CacheRuntime(['orders' => $orders, 'billing' => $this->createStub(L2CacheApi::class)]);

        $subset = $runtime->subset([' orders ', 'orders']);
        self::assertSame(['orders'], $subset->names());
        self::assertSame($orders, $subset->cache('orders'));
        self::assertSame($runtime, $runtime->subset([]));
        self::assertSame(['billing', 'orders'], $runtime->names());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Unknown L2 cache runtime entry 'billing'");
        $subset->cache('billing');
    }

    public function testRuntimeAggregatesRegionsAndBroadcastsEvictions(): void
    {
        $state = (object)[
            'entityEvictions' => [],
            'collectionEvictions' => [],
            'queryEvictions' => [],
            'allEvictions' => 0,
        ];

        $userCache = new class ($state) implements L2CacheApi {
            public function __construct(private object $state) {}

            public function containsEntity(string $type, array|int|string $id): bool
            {
                return $type === 'App\\Entity\\User' && $id === 1;
            }

            public function evictEntity(string $type, array|int|string $id): void
            {
            }

            public function evictEntityRegion(string $type): void
            {
                $this->state->entityEvictions[] = 'user:' . $type;
            }

            public function entityCacheRegions(): array
            {
                return ['users.entity'];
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
                $this->state->collectionEvictions[] = 'user:' . $relationId;
            }

            public function collectionCacheRegions(): array
            {
                return [];
            }

            public function queryCacheRegions(): array
            {
                return ['users.list'];
            }

            public function evictQueryRegions(?array $regions = null): void
            {
                $this->state->queryEvictions[] = $regions ?? [];
            }

            public function evictAllRegions(): void
            {
                $this->state->allEvictions++;
            }
        };

        $postCache = new class ($state) implements L2CacheApi {
            public function __construct(private object $state) {}

            public function containsEntity(string $type, array|int|string $id): bool
            {
                return false;
            }

            public function evictEntity(string $type, array|int|string $id): void
            {
            }

            public function evictEntityRegion(string $type): void
            {
                $this->state->entityEvictions[] = 'post:' . $type;
            }

            public function entityCacheRegions(): array
            {
                return ['posts.entity'];
            }

            public function containsCollection(string $relationId, array $params): bool
            {
                return $relationId === 'App\\Entity\\Post::comments';
            }

            public function evictCollection(string $relationId, array $params): void
            {
            }

            public function evictCollectionRegion(string $relationId): void
            {
                $this->state->collectionEvictions[] = 'post:' . $relationId;
            }

            public function collectionCacheRegions(): array
            {
                return ['posts.comments'];
            }

            public function queryCacheRegions(): array
            {
                return ['posts.list'];
            }

            public function evictQueryRegions(?array $regions = null): void
            {
                $this->state->queryEvictions[] = $regions ?? [];
            }

            public function evictAllRegions(): void
            {
                $this->state->allEvictions++;
            }
        };

        $runtime = new L2CacheRuntime([
            'users' => $userCache,
            'posts' => $postCache,
        ]);

        self::assertSame(['posts', 'users'], $runtime->names());
        self::assertTrue($runtime->containsEntity('App\\Entity\\User', 1));
        self::assertTrue($runtime->containsCollection('App\\Entity\\Post::comments', ['postId' => 1]));
        self::assertSame(['posts.entity', 'users.entity'], $runtime->entityCacheRegions());
        self::assertSame(['posts.comments'], $runtime->collectionCacheRegions());
        self::assertSame(['posts.list', 'users.list'], $runtime->queryCacheRegions());

        $runtime->evictEntityRegion('App\\Entity\\User');
        $runtime->evictCollectionRegion('App\\Entity\\Post::comments');
        $runtime->evictQueryRegions(['users.list']);
        $runtime->evictAllRegions();

        self::assertSame(
            ['post:App\\Entity\\User', 'user:App\\Entity\\User'],
            $state->entityEvictions
        );
        self::assertSame(
            ['post:App\\Entity\\Post::comments', 'user:App\\Entity\\Post::comments'],
            $state->collectionEvictions
        );
        self::assertSame([['users.list'], ['users.list']], $state->queryEvictions);
        self::assertSame(2, $state->allEvictions);
    }
}
