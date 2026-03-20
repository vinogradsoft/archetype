<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\L2FailureFactory;
use Test\Integration\Support\L2FailureRegion;
use Test\Integration\Support\L2FailureTimestampRegion;

final class CodegenCollectionCacheFailureModeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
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
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleNestedCache\ExampleNestedCacheRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [self::COLLECTION_REGION => 0]),
                [],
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

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        $mapper = $parser->parseFile(self::rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml'));
        foreach ($generator->write($mapper, $outDir) as $file) {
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

final class CollectionCacheFailureTestClient implements Client
{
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
    public function selectStream(string $query, ?array $bindValues = null): iterable
    {
        foreach ($this->select($query, $bindValues) as $row) {
            yield $row;
        }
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
