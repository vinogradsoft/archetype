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

final class CodegenCollectionCacheDynamicFieldsGuardRuntimeTest extends TestCase
{
    private const DIRECT_COLLECTION_REGION = 'posts.comments.dynamic-fields-guarded';
    private const DIRECT_RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleDynamicFieldsGuardedCache\\Post::comments';
    private const GRAPH_COLLECTION_REGION = 'posts.comments.graph-fields-guarded';
    private const GRAPH_RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleGraphFieldsGuardedCache\\Post::comments';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testDirectDynamicFieldsGuardEvictsCurrentKeyWhenKeyFieldIsNotMutated(): void
    {
        $client = new GuardedDynamicFieldsCollectionCacheTestClient(false, new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::DIRECT_COLLECTION_REGION);

        $this->createDirectMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = self::collectionKey(self::DIRECT_RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $otherKey = self::collectionKey(self::DIRECT_RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::DIRECT_RELATION_ID]], 0);

        $mapper = $this->createDirectMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicFieldsGuardedCache\Comment();
        $comment->id = 10;
        $comment->postId = 1;
        $comment->body = 'B';

        $mapper->updateComment($comment, ['body' => true]);

        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($currentKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
    }

    public function testDirectDynamicFieldsGuardRejectsMutatingKeyFieldBeforeWrite(): void
    {
        $client = new GuardedDynamicFieldsCollectionCacheTestClient(false, new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::DIRECT_COLLECTION_REGION);

        $this->createDirectMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = self::collectionKey(self::DIRECT_RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $mapper = $this->createDirectMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleDynamicFieldsGuardedCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'B';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleDynamicFieldsGuardedCache\\Post::comments' requires deterministic old-key source when dynamic fields mutate collection key."
        );

        try {
            $mapper->updateComment($comment, ['postId' => true]);
        } finally {
            self::assertSame(0, $client->updateCount());
            self::assertArrayHasKey($currentKey, $collectionRegion->items());
        }
    }

    public function testWriteGraphDynamicFieldsGuardEvictsCurrentKeyWhenKeyFieldIsNotMutated(): void
    {
        $client = new GuardedDynamicFieldsCollectionCacheTestClient(true, new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::GRAPH_COLLECTION_REGION);

        $this->createGraphMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = self::collectionKey(self::GRAPH_RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $otherKey = self::collectionKey(self::GRAPH_RELATION_ID, ['postId' => 99]);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::GRAPH_RELATION_ID]], 0);

        $mapper = $this->createGraphMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\Comment();
        $comment->id = 10;
        $comment->postId = 1;
        $comment->body = 'B';

        $mapper->updateGraph($comment, ['body' => true]);

        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($currentKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
    }

    public function testWriteGraphDynamicFieldsGuardRejectsMutatingKeyFieldBeforeWrite(): void
    {
        $client = new GuardedDynamicFieldsCollectionCacheTestClient(true, new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::GRAPH_COLLECTION_REGION);

        $this->createGraphMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = self::collectionKey(self::GRAPH_RELATION_ID, ['postId' => 1]);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $mapper = $this->createGraphMapper($client, $collectionRegion);
        $comment = new \Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'B';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleGraphFieldsGuardedCache\\Post::comments' requires deterministic old-key source when dynamic fields mutate collection key."
        );

        try {
            $mapper->updateGraph($comment, ['postId' => true]);
        } finally {
            self::assertSame(0, $client->updateCount());
            self::assertArrayHasKey($currentKey, $collectionRegion->items());
        }
    }

    private function createDirectMapper(
        GuardedDynamicFieldsCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleDynamicFieldsGuardedCache\ExampleDynamicFieldsGuardedCacheRegistry::create(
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
        GuardedDynamicFieldsCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\ExampleGraphFieldsGuardedCacheRegistry::create(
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
            'tests/fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-fields-guarded.xml',
            'tests/fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields-guarded.xml',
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

final class GuardedDynamicFieldsCollectionCacheTestClient implements Client
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, list<array<string, mixed>>> */
    private array $commentsByPostId = [];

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
