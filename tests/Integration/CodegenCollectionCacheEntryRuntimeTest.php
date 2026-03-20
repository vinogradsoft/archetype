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

final class CodegenCollectionCacheEntryRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments';
    private const ENTITY_REGION = 'comments.entity';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testCollectionRegionStoresOrderedIdsOnly(): void
    {
        $client = new TargetEntityCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $entityRegion = new L2FailureRegion(self::ENTITY_REGION);
        $mapper = $this->createMapper($client, $collectionRegion, $entityRegion);

        $posts = $mapper->findPostsByUser(7);

        self::assertCount(1, $posts);
        self::assertCount(1, $collectionRegion->items());

        $entry = array_values($collectionRegion->items())[0];
        self::assertIsArray($entry);
        self::assertArrayHasKey('ids', $entry);
        self::assertArrayNotHasKey('rows', $entry);
        self::assertSame(
            [
                ['id' => 10],
                ['id' => 11],
            ],
            $entry['ids']
        );

        $meta = $entry['meta'] ?? null;
        self::assertIsArray($meta);
        self::assertSame(
            'Archetype\\Codegen\\Post\\ExampleTargetEntityCollectionCache\\Post::comments',
            $meta['relation'] ?? null
        );
        self::assertIsString($meta['key'] ?? null);
        self::assertNotSame('', $meta['key']);
        self::assertFalse($entityRegion->isEmpty());
    }

    public function testIdsOnlyCollectionEntryRehydratesFromEntityCacheWithoutRelationSelect(): void
    {
        $client = new TargetEntityCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $entityRegion = new L2FailureRegion(self::ENTITY_REGION);

        $this->createMapper($client, $collectionRegion, $entityRegion)->findPostsByUser(7);
        self::assertSame(1, $client->postSelectCount());
        self::assertSame(1, $client->commentSelectCount());
        self::assertSame(0, $client->commentByIdSelectCount());

        $posts = $this->createMapper($client, $collectionRegion, $entityRegion)->findPostsByUser(7);

        self::assertCount(1, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertSame(2, $client->postSelectCount());
        self::assertSame(1, $client->commentSelectCount());
        self::assertSame(0, $client->commentByIdSelectCount());
    }

    public function testIdsOnlyCollectionEntryFallsBackToSafeByIdLookupWhenEntityCacheIsCold(): void
    {
        $client = new TargetEntityCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);
        $entityRegion = new L2FailureRegion(self::ENTITY_REGION);

        $this->createMapper($client, $collectionRegion, $entityRegion)->findPostsByUser(7);
        $entityRegion->evictAll();

        $posts = $this->createMapper($client, $collectionRegion, $entityRegion)->findPostsByUser(7);

        self::assertCount(1, $posts);
        self::assertCount(2, MapperHelper::readKey($posts[0], 'comments'));
        self::assertSame(2, $client->postSelectCount());
        self::assertSame(1, $client->commentSelectCount());
        self::assertSame(2, $client->commentByIdSelectCount());
    }

    private function createMapper(
        TargetEntityCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion,
        L2FailureRegion $entityRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleTargetEntityCollectionCache\ExampleTargetEntityCollectionCacheRegistry::create(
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

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $outDir = self::rootPath('var/generated');
        $files = [];

        $mapper = $parser->parseFile(
            self::rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-entity.xml')
        );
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

final class TargetEntityCollectionCacheTestClient implements Client
{
    /** @var array<int, array<int, array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $commentsByPostId = [];

    /** @var array<int, array<string, mixed>> */
    private array $commentsById = [];

    private int $postSelectCount = 0;
    private int $commentSelectCount = 0;
    private int $commentByIdSelectCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $comments = [
            ['id' => 10, 'post_id' => 1, 'body' => 'A'],
            ['id' => 11, 'post_id' => 1, 'body' => 'B'],
        ];

        $this->postsByUserId = [
            7 => [
                ['post_id' => 1, 'post_title' => 'Post 1'],
            ],
        ];
        $this->commentsByPostId = [
            1 => $comments,
        ];
        $this->commentsById = [
            10 => $comments[0],
            11 => $comments[1],
        ];
        $this->postSelectCount = 0;
        $this->commentSelectCount = 0;
        $this->commentByIdSelectCount = 0;
    }

    public function postSelectCount(): int
    {
        return $this->postSelectCount;
    }

    public function commentSelectCount(): int
    {
        return $this->commentSelectCount;
    }

    public function commentByIdSelectCount(): int
    {
        return $this->commentByIdSelectCount;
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
}
