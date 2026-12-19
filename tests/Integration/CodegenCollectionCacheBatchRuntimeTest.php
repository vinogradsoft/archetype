<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\L2FailureFactory;
use Test\Integration\Support\L2FailureRegion;
use Test\Integration\Support\L2FailureTimestampRegion;

final class CodegenCollectionCacheBatchRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments';
    private const ENTITY_REGION = 'comments.entity';
    private const RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleBatchCollectionCache\\Post::comments';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testPendingForeignKeyEditCannotMoveCachedRowsToAnotherOwner(): void
    {
        $client = new BatchCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();
        $collections = new L2FailureRegion(self::COLLECTION_REGION);
        $entities = new L2FailureRegion(self::ENTITY_REGION);
        $mapper = $this->createMapper($client, $collections, $entities);
        $edited = $mapper->getCommentById(10);
        $edited->postId = 2;

        $local = $mapper->findPostsByUser(7);
        $fresh = $this->createMapper($client, $collections, $entities)->findPostsByUser(7);
        self::assertSame([10, 11], array_column($fresh[0]->comments, 'id'));
        self::assertSame([20], array_column($fresh[1]->comments, 'id'));
        self::assertSame(1, $fresh[0]->comments[0]->postId);
        self::assertSame($edited, $local[0]->comments[0]);
        self::assertSame(2, $edited->postId);
        self::assertSame(1, $client->commentBatchSelectCount());
    }

    public function testBatchCollectionWarmPathUsesPerOwnerCollectionCache(): void
    {
        $client = new BatchCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $entityRegion = new L2FailureRegion(self::ENTITY_REGION);

        $mapper = $this->createMapper($client, $collectionRegion, $entityRegion);
        $posts = $mapper->findPostsByUser(7);

        self::assertCount(2, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertCount(1, MapperHelper::readKey($posts[1], 'comments'));
        self::assertSame(1, $client->postSelectCount());
        self::assertSame(1, $client->commentBatchSelectCount());
        self::assertSame([1, 2], $client->lastBatchIds());
        self::assertSame(0, $client->commentSelectCount());
        self::assertSame(0, $client->commentByIdSelectCount());

        $posts = $this->createMapper($client, $collectionRegion, $entityRegion)->findPostsByUser(7);

        self::assertCount(2, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertCount(1, MapperHelper::readKey($posts[1], 'comments'));
        self::assertSame(2, $client->postSelectCount());
        self::assertSame(1, $client->commentBatchSelectCount());
        self::assertSame(0, $client->commentSelectCount());
        self::assertSame(0, $client->commentByIdSelectCount());
    }

    public function testBatchCollectionPartialMissFetchesOnlyMissingOwnerKeys(): void
    {
        $client = new BatchCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $entityRegion = new L2FailureRegion(self::ENTITY_REGION);

        $mapper = $this->createMapper($client, $collectionRegion, $entityRegion);
        $mapper->findPostsByUser(7);
        self::assertTrue($mapper->containsCollection(self::RELATION_ID, ['postId' => '2']));
        $mapper->evictCollection(self::RELATION_ID, ['postId' => '2']);
        self::assertFalse($mapper->containsCollection(self::RELATION_ID, ['postId' => 2]));
        self::assertTrue($mapper->containsCollection(self::RELATION_ID, ['postId' => 1]));

        $posts = $this->createMapper($client, $collectionRegion, $entityRegion)->findPostsByUser(7);

        self::assertCount(2, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertCount(1, MapperHelper::readKey($posts[1], 'comments'));
        self::assertSame(2, $client->postSelectCount());
        self::assertSame(2, $client->commentBatchSelectCount());
        self::assertSame([2], $client->lastBatchIds());
        self::assertSame(0, $client->commentSelectCount());
        self::assertSame(0, $client->commentByIdSelectCount());
    }

    private function createMapper(
        BatchCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion,
        L2FailureRegion $entityRegion
    ): \Archetype\Codegen\Post\ExampleBatchCollectionCache\ExampleBatchCollectionCacheMapper {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleBatchCollectionCache\ExampleBatchCollectionCacheRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [
                    self::COLLECTION_REGION => 0,
                    self::ENTITY_REGION => 0,
                ]),
                [self::ENTITY_REGION => $entityRegion],
                [self::COLLECTION_REGION => $collectionRegion],
                [],
                new L2FailureTimestampRegion('timestamps')
            )
        );
    }

    private static function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        $mapping = $compiler->compileFile(
            self::rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-batch.xml')
        );
        foreach ($generator->write($mapping, $outDir) as $file) {
            $files[$file] = true;
        }

        foreach (array_keys($files) as $file) {
            require_once $file;
        }

        self::$generated = true;
    }

    private static function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}

final class BatchCollectionCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $commentsByPostId = [];

    /** @var array<int, array<string, mixed>> */
    private array $commentsById = [];

    private int $postSelectCount = 0;
    private int $commentSelectCount = 0;
    private int $commentBatchSelectCount = 0;
    private int $commentByIdSelectCount = 0;

    /** @var list<int> */
    private array $lastBatchIds = [];

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $comments = [
            1 => [
                ['id' => 10, 'post_id' => 1, 'body' => 'A'],
                ['id' => 11, 'post_id' => 1, 'body' => 'B'],
            ],
            2 => [
                ['id' => 20, 'post_id' => 2, 'body' => 'C'],
            ],
        ];

        $this->postsByUserId = [
            7 => [
                ['post_id' => 1, 'post_title' => 'Post 1'],
                ['post_id' => 2, 'post_title' => 'Post 2'],
            ],
        ];
        $this->commentsByPostId = $comments;
        $this->commentsById = [
            10 => $comments[1][0],
            11 => $comments[1][1],
            20 => $comments[2][0],
        ];
        $this->postSelectCount = 0;
        $this->commentSelectCount = 0;
        $this->commentBatchSelectCount = 0;
        $this->commentByIdSelectCount = 0;
        $this->lastBatchIds = [];
    }

    public function postSelectCount(): int
    {
        return $this->postSelectCount;
    }

    public function commentSelectCount(): int
    {
        return $this->commentSelectCount;
    }

    public function commentBatchSelectCount(): int
    {
        return $this->commentBatchSelectCount;
    }

    public function commentByIdSelectCount(): int
    {
        return $this->commentByIdSelectCount;
    }

    /**
     * @return list<int>
     */
    public function lastBatchIds(): array
    {
        return $this->lastBatchIds;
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

            return $this->postsByUserId[(int) $userId] ?? [];
        }

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE post_id =')) {
            $this->commentSelectCount++;
            $postId = $this->extractFirstScalar($bindValues);
            if (!is_int($postId) && !is_string($postId)) {
                return [];
            }

            return $this->commentsByPostId[(int) $postId] ?? [];
        }

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE post_id IN')) {
            $this->commentBatchSelectCount++;
            $ids = $this->extractBatchIds($bindValues);
            $this->lastBatchIds = $ids;

            $rows = [];
            foreach ($ids as $id) {
                foreach ($this->commentsByPostId[$id] ?? [] as $row) {
                    $rows[] = $row;
                }
            }

            return $rows;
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
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
    }

    #[\Override]
    public function update(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
    }

    #[\Override]
    public function delete(string $query, ?array $bindValues = null): array
    {
        return ['lastInsertId' => '0', 'rowCount' => 0, 'rows' => []];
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

    /**
     * @return list<int>
     */
    private function extractBatchIds(?array $bindValues): array
    {
        if (!is_array($bindValues) || $bindValues === []) {
            return [];
        }

        $ids = [];
        foreach ($bindValues as $value) {
            if (is_int($value) || is_string($value)) {
                $ids[] = (int) $value;
            }
        }

        return $ids;
    }
}
