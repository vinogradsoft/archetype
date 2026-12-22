<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\Client;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\CollectionCacheFixture;
use Test\Integration\Support\L2FailureRegion;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;

final class CodegenCollectionCacheFailureModeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments';

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml'));
    }

    public function testReadPathFallsBackToDbWhenCollectionRegionGetThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new CollectionCacheFailureTestClient($tx);
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $collectionRegion->setFail('get');

        $posts = $this->createMapper($client, $collectionRegion)->findPostsByUser(7);

        self::assertCount(1, $posts);
        $comments = MapperHelper::readKey($posts[0], 'comments');
        self::assertIsArray($comments);
        self::assertCount(2, $comments);
        self::assertSame(1, $client->postSelectCount());
        self::assertSame(1, $client->commentSelectCount());
        self::assertGreaterThanOrEqual(1, $collectionRegion->getCalls);
    }

    public function testReadPathStillReturnsRelationsWhenCollectionStoreThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new CollectionCacheFailureTestClient($tx);
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $collectionRegion->setFail('put');
        $mapper = $this->createMapper($client, $collectionRegion);

        $posts = $mapper->findPostsByUser(7);
        self::assertCount(1, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertSame(1, $client->commentSelectCount());
        self::assertTrue($collectionRegion->isEmpty());

        $posts = $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        self::assertCount(1, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertSame(2, $client->commentSelectCount());
    }

    public function testWritePathStillCommitsWhenCollectionEvictThrows(): void
    {
        $tx = new NoopTransactionExecutor('default');
        $client = new CollectionCacheFailureTestClient($tx);
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $mapper = $this->createMapper($client, $collectionRegion);
        $mapper->findPostsByUser(7);
        self::assertFalse($collectionRegion->isEmpty());

        $collectionRegion->setFail('evict');
        $comment = new \Archetype\Codegen\Post\ExampleNestedCache\Comment();
        MapperHelper::assignKey($comment, 'id', 10);
        MapperHelper::assignKey($comment, 'postId', 1);
        MapperHelper::assignKey($comment, 'body', 'updated');

        self::assertTrue($tx->beginTransaction());
        $mapper->updateComment($comment);
        self::assertTrue($tx->commit());

        self::assertSame(1, $client->updateCount());
        self::assertSame(1, $collectionRegion->evictCalls);
        self::assertFalse($collectionRegion->isEmpty());
    }

    private function createMapper(CollectionCacheFailureTestClient $client, L2FailureRegion $collectionRegion): object
    {
        return CollectionCacheFixture::mapper(
            \Archetype\Codegen\Post\ExampleNestedCache\ExampleNestedCacheRegistry::create(...),
            $client, $collectionRegion,
        );
    }
}

final class CollectionCacheFailureTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $commentsByPostId = [];

    private int $postSelectCount = 0;
    private int $commentSelectCount = 0;
    private int $updateCount = 0;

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
                ['id' => 10, 'post_id' => 1, 'body' => 'A'],
                ['id' => 11, 'post_id' => 1, 'body' => 'B'],
            ],
        ];
    }

    public function postSelectCount(): int
    {
        return $this->postSelectCount;
    }

    public function commentSelectCount(): int
    {
        return $this->commentSelectCount;
    }

    public function updateCount(): int
    {
        return $this->updateCount;
    }

    #[\Override]
    public function select(string $query, ?array $bindValues = null): array
    {
        if (str_contains($query, 'FROM posts p')) {
            $this->postSelectCount++;
            $userId = $this->extractFirstScalar($bindValues);
            if (!is_int($userId) && !is_string($userId)) {
                return [];
            }

            return $this->postsByUserId[(int)$userId] ?? [];
        }

        if (str_contains($query, 'FROM comments')) {
            $this->commentSelectCount++;
            $postId = $this->extractFirstScalar($bindValues);
            if (!is_int($postId) && !is_string($postId)) {
                return [];
            }

            return $this->commentsByPostId[(int)$postId] ?? [];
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
        return ['rowCount' => 1];
    }

    #[\Override]
    public function getTransactionManager(): TransactionExecutor
    {
        return $this->transaction;
    }

    private function extractFirstScalar(?array $bindValues): int|string|float|bool|null
    {
        if (!is_array($bindValues)) {
            return null;
        }

        foreach ($bindValues as $value) {
            if (is_scalar($value) || $value === null) {
                return $value;
            }
        }

        return null;
    }
}
