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

final class CodegenCollectionCacheDynamicLookupRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments.dynamic-lookup';
    private const RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleDynamicLookupCache\\Post::comments';

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup.xml'));
    }

    public function testDetachedDynamicUpdateUsesLookupToEvictOldAndNewCollectionKeys(): void
    {
        $client = new DynamicLookupCollectionCacheTestClient(new NoopTransactionExecutor('default'));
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
        $comment = new \Archetype\Codegen\Post\ExampleDynamicLookupCache\Comment();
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

    public function testDirectDeleteUsesLookupToEvictOldCollectionKeyWhenEntityDoesNotCarryOwnerKey(): void
    {
        $client = new DynamicLookupCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicLookupCache\Comment();
        $comment->id = 10;

        self::assertSame(0, $client->commentByIdSelectCount());
        self::assertSame(1, $mapper->deleteComment($comment));

        self::assertSame(1, $client->commentByIdSelectCount());
        self::assertSame(1, $client->deleteCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    public function testWriteGraphUpdateUsesLookupToEvictOldAndNewCollectionKeys(): void
    {
        $client = new DynamicLookupCollectionCacheTestClient(new NoopTransactionExecutor('default'));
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
        $comment = new \Archetype\Codegen\Post\ExampleDynamicLookupCache\Comment();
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

    public function testWriteGraphDeleteUsesLookupToEvictOldCollectionKeyWhenEntityDoesNotCarryOwnerKey(): void
    {
        $client = new DynamicLookupCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicLookupCache\Comment();
        $comment->id = 10;

        self::assertSame(0, $client->commentByIdSelectCount());
        $mapper->deleteGraph($comment);

        self::assertSame(1, $client->commentByIdSelectCount());
        self::assertSame(1, $client->deleteCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createMapper(
        DynamicLookupCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        return CollectionCacheFixture::mapper(
            \Archetype\Codegen\Post\ExampleDynamicLookupCache\ExampleDynamicLookupCacheRegistry::create(...),
            $client, $collectionRegion,
        );
    }
}

final class DynamicLookupCollectionCacheTestClient implements Client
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
    private int $deleteCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $this->postsByUserId = [
            7 => [
                ['post_id' => 1, 'post_title' => 'Post 1'],
            ],
        ];
        $this->commentsByPostId = [
            1 => [
                ['id' => 10, 'body' => 'A'],
            ],
        ];
        $this->commentsById = [
            10 => ['id' => 10, 'post_id' => 1, 'body' => 'A'],
        ];
        $this->commentByIdSelectCount = 0;
        $this->updateCount = 0;
        $this->deleteCount = 0;
    }

    public function commentByIdSelectCount(): int
    {
        return $this->commentByIdSelectCount;
    }

    public function updateCount(): int
    {
        return $this->updateCount;
    }

    public function deleteCount(): int
    {
        return $this->deleteCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'FROM posts p')) {
            $userId = $this->extractFirstScalar($bindValues);
            if (!is_int($userId) && !is_string($userId)) {
                return [];
            }

            return $this->postsByUserId[(int) $userId] ?? [];
        }

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE post_id =')) {
            $postId = $this->extractFirstScalar($bindValues);
            if (!is_int($postId) && !is_string($postId)) {
                return [];
            }

            return $this->commentsByPostId[(int) $postId] ?? [];
        }

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE id =')) {
            $this->commentByIdSelectCount++;
            $commentId = $this->extractFirstScalar($bindValues);
            if (!is_int($commentId) && !is_string($commentId)) {
                return [];
            }

            $row = $this->commentsById[(int) $commentId] ?? null;
            return $row !== null ? [$row] : [];
        }

        return [];
    }

    #[\Override]
    public function insert(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '1', 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'UPDATE comments')) {
            $this->updateCount++;
            $values = array_values(array_filter(
                is_array($bindValues) ? $bindValues : [],
                static fn(mixed $value): bool => is_int($value) || is_string($value)
            ));
            $newPostId = $values[0] ?? null;
            $commentId = $values[1] ?? null;
            if ((is_int($newPostId) || is_string($newPostId)) && (is_int($commentId) || is_string($commentId))) {
                $this->commentsById[(int) $commentId]['post_id'] = (int) $newPostId;
            }
        }

        return ['lastInsertId' => '0', 'rowCount' => 1, 'rows' => []];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'DELETE FROM comments')) {
            $this->deleteCount++;
            $commentId = $this->extractFirstScalar($bindValues);
            if (is_int($commentId) || is_string($commentId)) {
                $row = $this->commentsById[(int) $commentId] ?? null;
                if ($row !== null) {
                    unset($this->commentsById[(int) $commentId]);
                    $postId = (int) ($row['post_id'] ?? 0);
                    if ($postId !== 0 && isset($this->commentsByPostId[$postId])) {
                        $this->commentsByPostId[$postId] = array_values(array_filter(
                            $this->commentsByPostId[$postId],
                            static fn(array $comment): bool => (int) ($comment['id'] ?? 0) !== (int) $commentId
                        ));
                    }
                    return ['rowCount' => 1];
                }
            }
        }

        return ['rowCount' => 0];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    private function extractFirstScalar(?array $bindValues): int|string|null
    {
        if (!is_array($bindValues) || $bindValues === []) {
            return null;
        }

        $value = reset($bindValues);
        return is_int($value) || is_string($value) ? $value : null;
    }
}
