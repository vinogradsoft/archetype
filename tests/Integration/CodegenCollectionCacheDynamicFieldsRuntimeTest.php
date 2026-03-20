<?php
declare(strict_types=1);

namespace Test\Integration;

require_once __DIR__ . '/Support/L2CacheFailureDoubles.php';

use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\NoopTransactionExecutor;
use Archetype\Database\TransactionExecutor;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\L2FailureFactory;
use Test\Integration\Support\L2FailureRegion;
use Test\Integration\Support\L2FailureTimestampRegion;

final class CodegenCollectionCacheDynamicFieldsRuntimeTest extends TestCase
{
    private const DIRECT_COLLECTION_REGION = 'posts.comments.dynamic-fields';
    private const DIRECT_RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleDynamicFieldsCache\\Post::comments';
    private const GRAPH_COLLECTION_REGION = 'posts.comments.graph-fields';
    private const GRAPH_RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleGraphFieldsCache\\Post::comments';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testDetachedDynamicFieldsUpdateUsesLookupToEvictOldAndNewCollectionKeys(): void
    {
        $client = new DynamicFieldsCollectionCacheTestClient(false, new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::DIRECT_COLLECTION_REGION);

        $this->createDirectMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = self::collectionKey(self::DIRECT_RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = self::collectionKey(self::DIRECT_RELATION_ID, ['postId' => 2]);
        $otherKey = self::collectionKey(self::DIRECT_RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::DIRECT_RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::DIRECT_RELATION_ID]], 0);

        $mapper = $this->createDirectMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicFieldsCache\Comment();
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

    public function testWriteGraphDynamicFieldsUpdateUsesLookupToEvictOldAndNewCollectionKeys(): void
    {
        $client = new DynamicFieldsCollectionCacheTestClient(true, new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::GRAPH_COLLECTION_REGION);

        $this->createGraphMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = self::collectionKey(self::GRAPH_RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = self::collectionKey(self::GRAPH_RELATION_ID, ['postId' => 2]);
        $otherKey = self::collectionKey(self::GRAPH_RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::GRAPH_RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::GRAPH_RELATION_ID]], 0);

        $mapper = $this->createGraphMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleGraphFieldsCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'B';

        self::assertSame(0, $client->commentByIdSelectCount());
        $mapper->updateGraph($comment, ['postId' => true]);

        self::assertSame(1, $client->commentByIdSelectCount());
        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createDirectMapper(
        DynamicFieldsCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleDynamicFieldsCache\ExampleDynamicFieldsCacheRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [
                    self::DIRECT_COLLECTION_REGION => 0,
                ]),
                [],
                [self::DIRECT_COLLECTION_REGION => $collectionRegion],
                [],
                new L2FailureTimestampRegion('timestamps')
            )
        );
    }

    private function createGraphMapper(
        DynamicFieldsCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleGraphFieldsCache\ExampleGraphFieldsCacheRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [
                    self::GRAPH_COLLECTION_REGION => 0,
                ]),
                [],
                [self::GRAPH_COLLECTION_REGION => $collectionRegion],
                [],
                new L2FailureTimestampRegion('timestamps')
            )
        );
    }

    private static function collectionKey(string $relationId, array $params): string
    {
        return md5($relationId . "\0" . serialize($params));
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

        foreach ([
            'tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields.xml',
            'tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields.xml',
        ] as $relativePath) {
            $mapper = $parser->parseFile(self::rootPath($relativePath));
            foreach ($generator->write($mapper, $outDir) as $file) {
                $files[$file] = true;
            }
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

final class DynamicFieldsCollectionCacheTestClient implements Client
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $commentsByPostId = [];

    /** @var array<int, array<string, mixed>> */
    private array $commentsById = [];

    private int $commentByIdSelectCount = 0;
    private int $updateCount = 0;

    public function __construct(
        private readonly bool $includePostIdInCollectionRows,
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
            1 => [[
                'id' => 10,
                'body' => 'A',
            ]],
        ];
        if ($this->includePostIdInCollectionRows) {
            $this->commentsByPostId[1][0]['post_id'] = 1;
        }
        $this->commentsById = [
            10 => ['id' => 10, 'post_id' => 1, 'body' => 'A'],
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
}
