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

final class CodegenCollectionCacheOwnerFieldsGuardRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments.owner-dynamic-guarded';
    private const RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleOwnerDynamicGuardedCache\\Post::comments';

    public static function setUpBeforeClass(): void
    {
        GeneratedClasses::loadXml(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-guarded.xml'));
    }

    public function testOwnerDynamicFieldsGuardEvictsCurrentKeyWhenKeyFieldIsNotMutated(): void
    {
        $client = new OwnerFieldsGuardCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = CollectionCacheFixture::key(self::RELATION_ID, ['postSlug' => 'alpha']);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postSlug' => 'gamma']);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $post = new \Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\Post();
        $post->id = 1;
        $post->slug = 'alpha';
        $post->title = 'Updated';

        $mapper->updatePost($post, ['title' => true]);

        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($currentKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
    }

    public function testOwnerDynamicFieldsGuardRejectsMutatingKeyFieldBeforeWrite(): void
    {
        $client = new OwnerFieldsGuardCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = CollectionCacheFixture::key(self::RELATION_ID, ['postSlug' => 'alpha']);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $mapper = $this->createMapper($client, $collectionRegion);
        $post = new \Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\Post();
        $post->id = 1;
        $post->slug = 'beta';
        $post->title = 'Updated';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleOwnerDynamicGuardedCache\\Post::comments' requires deterministic old-key source when dynamic fields mutate collection key."
        );

        try {
            $mapper->updatePost($post, ['slug' => true]);
        } finally {
            self::assertSame(0, $client->updateCount());
            self::assertArrayHasKey($currentKey, $collectionRegion->items());
        }
    }

    public function testWriteGraphOwnerDynamicFieldsGuardEvictsCurrentKeyWhenKeyFieldIsNotMutated(): void
    {
        $client = new OwnerFieldsGuardCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = CollectionCacheFixture::key(self::RELATION_ID, ['postSlug' => 'alpha']);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $otherKey = CollectionCacheFixture::key(self::RELATION_ID, ['postSlug' => 'gamma']);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $post = new \Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\Post();
        $post->id = 1;
        $post->slug = 'alpha';
        $post->title = 'Updated';

        $mapper->updateGraph($post, ['title' => true]);

        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($currentKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
    }

    public function testWriteGraphOwnerDynamicFieldsGuardRejectsMutatingKeyFieldBeforeWrite(): void
    {
        $client = new OwnerFieldsGuardCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $currentKey = CollectionCacheFixture::key(self::RELATION_ID, ['postSlug' => 'alpha']);
        self::assertArrayHasKey($currentKey, $collectionRegion->items());

        $mapper = $this->createMapper($client, $collectionRegion);
        $post = new \Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\Post();
        $post->id = 1;
        $post->slug = 'beta';
        $post->title = 'Updated';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            "Cached collection relation 'Archetype\\Codegen\\Post\\ExampleOwnerDynamicGuardedCache\\Post::comments' requires deterministic old-key source when dynamic fields mutate collection key."
        );

        try {
            $mapper->updateGraph($post, ['slug' => true]);
        } finally {
            self::assertSame(0, $client->updateCount());
            self::assertArrayHasKey($currentKey, $collectionRegion->items());
        }
    }

    private function createMapper(
        OwnerFieldsGuardCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        return CollectionCacheFixture::mapper(
            \Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\ExampleOwnerDynamicGuardedCacheRegistry::create(...),
            $client, $collectionRegion,
        );
    }
}

final class OwnerFieldsGuardCollectionCacheTestClient implements Client
{
    use \Test\Support\StreamsSelectedRows;

    /** @var array<int, list<array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $commentsBySlug = [];

    private int $updateCount = 0;

    public function __construct(
        private readonly TransactionExecutor $transaction
    ) {
    }

    public function seed(): void
    {
        $this->postsByUserId = [
            7 => [[
                'post_id' => 1,
                'post_slug' => 'alpha',
                'post_title' => 'Post 1',
            ]],
        ];
        $this->commentsBySlug = [
            'alpha' => [[
                'id' => 10,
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

        if (str_contains($query, 'FROM comments') && str_contains($query, 'WHERE post_slug =')) {
            $slug = $this->extractFirstScalar($bindValues);
            if (!is_string($slug) && !is_int($slug)) {
                return [];
            }

            return $this->commentsBySlug[(string) $slug] ?? [];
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
        if (str_contains($query, 'UPDATE posts')) {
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
