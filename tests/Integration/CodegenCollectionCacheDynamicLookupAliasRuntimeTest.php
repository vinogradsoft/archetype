<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Database\Client;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\CollectionCacheFixture;
use Test\Integration\Support\L2FailureRegion;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;

final class CodegenCollectionCacheDynamicLookupAliasRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments.dynamic-lookup-alias';
    private const RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleDynamicLookupAliasCache\\Post::comments';

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup-alias.xml'));
    }

    public function testDetachedDynamicUpdateUsesTheDeclaredAliasOfThePhysicalOwner(): void
    {
        $client = new DynamicLookupAliasCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 2]);
        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicLookupAliasCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'B';

        self::assertSame(0, $client->commentByIdSelectCount());
        $mapper->updateComment($comment, ['postId' => true]);

        self::assertSame(1, $client->commentByIdSelectCount());
        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    public function testWriteGraphUpdateUsesTheDeclaredAliasOfThePhysicalOwner(): void
    {
        $client = new DynamicLookupAliasCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 2]);
        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicLookupAliasCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'B';

        self::assertSame(0, $client->commentByIdSelectCount());
        $mapper->updateGraph($comment);

        self::assertSame(1, $client->commentByIdSelectCount());
        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createMapper(
        DynamicLookupAliasCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        return CollectionCacheFixture::mapper(
            \Archetype\Codegen\Post\ExampleDynamicLookupAliasCache\ExampleDynamicLookupAliasCacheRegistry::create(...),
            $client, $collectionRegion,
        );
    }
}

final class DynamicLookupAliasCollectionCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, list<array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $commentsByPostId = [];

    /** @var array<int, array<string, mixed>> */
    private array $commentsById = [];

    private int $commentByIdSelectCount = 0;
    private int $updateCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $this->postsByUserId = [
            7 => [
                ['post_owner_ref' => 1, 'post_title' => 'Post 1'],
            ],
        ];
        $this->commentsByPostId = [
            1 => [
                ['id' => 10, 'post_owner_ref' => 1, 'body' => 'A'],
            ],
        ];
        $this->commentsById = [
            10 => ['id' => 10, 'post_owner_ref' => 1, 'body' => 'A'],
        ];
        $this->commentByIdSelectCount = 0;
        $this->updateCount = 0;
    }

    public function commentByIdSelectCount(): int
    {
        return $this->commentByIdSelectCount;
    }

    public function updateCount(): int
    {
        return $this->updateCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'FROM posts p') && str_contains($query, 'WHERE p.user_id =')) {
            $userId = $this->extractFirstScalar($bindValues);
            if (!is_int($userId) && !is_string($userId)) {
                return [];
            }

            return $this->postsByUserId[(int) $userId] ?? [];
        }

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE post_id =') && str_contains($query, 'ORDER BY id')) {
            $postId = $this->extractFirstScalar($bindValues);
            if (!is_int($postId) && !is_string($postId)) {
                return [];
            }

            return $this->commentsByPostId[(int) $postId] ?? [];
        }

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE id =')) {
            $this->commentByIdSelectCount++;
            $id = $this->extractFirstScalar($bindValues);
            if (!is_int($id) && !is_string($id)) {
                return [];
            }

            $row = $this->commentsById[(int) $id] ?? null;
            return $row === null ? [] : [$row];
        }

        return [];
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        return [];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        if (str_starts_with(trim($query), 'UPDATE comments')) {
            $this->updateCount++;
            return ['rowCount' => 1];
        }

        return ['rowCount' => 0];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return ['rowCount' => 0];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    private function extractFirstScalar(?array $bindValues): int|string|null
    {
        if ($bindValues === null || $bindValues === []) {
            return null;
        }

        $value = reset($bindValues);
        return is_int($value) || is_string($value) ? $value : null;
    }
}
