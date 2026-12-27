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

final class CodegenCollectionCacheWriteMapAliasWhereRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments.write-map-alias-where';
    private const RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleWriteMapAliasWhereCache\\Post::comments';

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-alias-where.xml'));
    }

    public function testDetachedWriteMapUpdateUsesWhereOldKeyAcrossAliasMismatch(): void
    {
        $client = new WriteMapAliasWhereCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 2]);
        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 3]);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleWriteMapAliasWhereCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->oldPostId = 1;
        $comment->body = 'B';

        $mapper->updateComment($comment);

        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    public function testWriteGraphUpdateUsesWhereOldKeyAcrossAliasMismatch(): void
    {
        $client = new WriteMapAliasWhereCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 2]);
        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postId' => 3]);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleWriteMapAliasWhereCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->oldPostId = 1;
        $comment->body = 'B';

        $mapper->updateGraph($comment);

        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createMapper(
        WriteMapAliasWhereCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        return CollectionCacheFixture::mapper(
            \Archetype\Codegen\Post\ExampleWriteMapAliasWhereCache\ExampleWriteMapAliasWhereCacheRegistry::create(...),
            $client, $collectionRegion,
        );
    }
}

final class WriteMapAliasWhereCollectionCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, list<array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $commentsByPostId = [];

    private int $updateCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $this->postsByUserId = [
            7 => [[
                'post_owner_ref' => 1,
                'post_title' => 'Post 1',
            ]],
        ];
        $this->commentsByPostId = [
            1 => [[
                'id' => 10,
                'post_owner_ref' => 1,
                'body' => 'A',
            ]],
        ];
        $this->updateCount = 0;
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

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE post_id =')) {
            $postId = $this->extractFirstScalar($bindValues);
            if (!is_int($postId) && !is_string($postId)) {
                return [];
            }

            return $this->commentsByPostId[(int) $postId] ?? [];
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
        }

        return ['rowCount' => 1];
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

    private function extractFirstScalar(?array $bindValues): mixed
    {
        if ($bindValues === null || $bindValues === []) {
            return null;
        }

        $first = reset($bindValues);
        if (is_array($first)) {
            return $first['value'] ?? null;
        }

        return $first;
    }
}
