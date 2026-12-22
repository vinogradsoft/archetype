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

final class CodegenCollectionCacheEntryRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments';
    private const ENTITY_REGION = 'comments.entity';

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-target-entity.xml'));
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

    public static function invalidReads(): iterable
    {
        $row = ['id' => 10, 'post_id' => 1, 'body' => 'wrong'];
        yield 'missing row' => [[]];
        yield 'multiple rows' => [[$row, $row]];
        yield 'wrong identity' => [[['id' => 12] + $row]];
        yield 'incomplete hydration' => [[['id' => 10, 'post_id' => 1]]];
        yield 'invalid identity' => [[['id' => true] + $row]];
    }

    /** @dataProvider invalidReads */
    public function testAnUnusableLookupRowReloadsTheEntireCollection(array $rows): void
    {
        $client = new TargetEntityCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();
        $collections = new L2FailureRegion(self::COLLECTION_REGION);
        $entities = new L2FailureRegion(self::ENTITY_REGION);
        $this->createMapper($client, $collections, $entities)->findPostsByUser(7);
        $entities->evictAll();
        $client->lookupResponse = $rows;
        $post = $this->createMapper($client, $collections, $entities)->findPostsByUser(7)[0];
        self::assertSame(['A', 'B'], array_column($post->comments, 'body'));
        self::assertSame(2, $client->commentSelectCount());
        self::assertSame(1, $client->commentByIdSelectCount());
    }

    public function testAnEntityEntryMissingAMappedColumnCannotHydrateTheCollection(): void
    {
        $client = new TargetEntityCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();
        $collections = new L2FailureRegion(self::COLLECTION_REGION);
        $entities = new L2FailureRegion(self::ENTITY_REGION);
        $this->createMapper($client, $collections, $entities)->findPostsByUser(7);
        foreach ($entities->items() as $key => $entry) {
            unset($entry['row']['body']);
            $entities->put((string)$key, $entry, 0);
        }
        $post = $this->createMapper($client, $collections, $entities)->findPostsByUser(7)[0];
        self::assertSame(['A', 'B'], array_column($post->comments, 'body'));
        self::assertSame(2, $client->commentSelectCount());
        self::assertSame(0, $client->commentByIdSelectCount());
    }

    private function createMapper(
        TargetEntityCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion,
        L2FailureRegion $entityRegion
    ): object {
        return CollectionCacheFixture::mapper(
            \Archetype\Codegen\Post\ExampleTargetEntityCollectionCache\ExampleTargetEntityCollectionCacheRegistry::create(...),
            $client, $collectionRegion, $entityRegion,
        );
    }
}

final class TargetEntityCollectionCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $commentsByPostId = [];

    /** @var array<int, array<string, mixed>> */
    private array $commentsById = [];
    public ?array $lookupResponse = null;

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
            if ($this->lookupResponse !== null) {
                return $this->lookupResponse;
            }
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
