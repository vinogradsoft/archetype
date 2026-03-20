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

final class CodegenCollectionCacheOwnerDynamicLookupRuntimeTest extends TestCase
{
    private const COLLECTION_REGION = 'posts.comments.owner-dynamic-lookup';
    private const RELATION_ID = 'Archetype\\Codegen\\Post\\ExampleOwnerDynamicLookupCache\\Post::comments';

    private static bool $generated = false;

    public static function setUpBeforeClass(): void
    {
        self::ensureGenerated();
    }

    public function testDetachedOwnerDynamicUpdateUsesLookupToEvictOldAndNewCollectionKeys(): void
    {
        $client = new OwnerDynamicLookupCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = self::collectionKey(['postSlug' => 'alpha']);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = self::collectionKey(['postSlug' => 'beta']);
        $otherKey = self::collectionKey(['postSlug' => 'gamma']);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $post = new \Archetype\Codegen\Post\ExampleOwnerDynamicLookupCache\Post();
        $post->id = 1;
        $post->slug = 'beta';
        $post->title = 'Post 1';

        self::assertSame(0, $client->postByIdSelectCount());
        $mapper->updatePost($post, ['slug' => true]);

        self::assertSame(1, $client->postByIdSelectCount());
        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    public function testWriteGraphOwnerDynamicUpdateUsesLookupToEvictOldAndNewCollectionKeys(): void
    {
        $client = new OwnerDynamicLookupCollectionCacheTestClient(new NoopTransactionExecutor('default'));
        $client->seed();

        $collectionRegion = new L2FailureRegion(self::COLLECTION_REGION);

        $this->createMapper($client, $collectionRegion)->findPostsByUser(7);
        $oldKey = self::collectionKey(['postSlug' => 'alpha']);
        self::assertArrayHasKey($oldKey, $collectionRegion->items());

        $newKey = self::collectionKey(['postSlug' => 'beta']);
        $otherKey = self::collectionKey(['postSlug' => 'gamma']);
        $collectionRegion->put($newKey, ['meta' => ['relation' => self::RELATION_ID]], 0);
        $collectionRegion->put($otherKey, ['meta' => ['relation' => self::RELATION_ID]], 0);

        $mapper = $this->createMapper($client, $collectionRegion);
        $post = new \Archetype\Codegen\Post\ExampleOwnerDynamicLookupCache\Post();
        $post->id = 1;
        $post->slug = 'beta';
        $post->title = 'Post 1';

        self::assertSame(0, $client->postByIdSelectCount());
        $mapper->updateGraph($post, ['slug' => true]);

        self::assertSame(1, $client->postByIdSelectCount());
        self::assertSame(1, $client->updateCount());
        self::assertArrayNotHasKey($oldKey, $collectionRegion->items());
        self::assertArrayNotHasKey($newKey, $collectionRegion->items());
        self::assertArrayHasKey($otherKey, $collectionRegion->items());
        self::assertSame(0, $collectionRegion->evictAllCalls);
    }

    private function createMapper(
        OwnerDynamicLookupCollectionCacheTestClient $client,
        L2FailureRegion $collectionRegion
    ): object {
        $registry = new ClientRegistry();
        $registry->register('default', static fn(): Client => $client);

        return \Archetype\Codegen\Post\ExampleOwnerDynamicLookupCache\ExampleOwnerDynamicLookupCacheRegistry::create(
            $registry,
            new L2FailureFactory(
                new RegionsConfiguration(0, [
                    self::COLLECTION_REGION => 0,
                ]),
                [],
                [self::COLLECTION_REGION => $collectionRegion],
                [],
                new L2FailureTimestampRegion('timestamps')
            )
        );
    }

    private static function collectionKey(array $params): string
    {
        return md5(self::RELATION_ID . "\0" . serialize($params));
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
            self::rootPath('tests/fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-lookup.xml')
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

final class OwnerDynamicLookupCollectionCacheTestClient implements Client
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $postsByUserId = [];

    /** @var array<string, list<array<string, mixed>>> */
    private array $commentsBySlug = [];

    /** @var array<int, array<string, mixed>> */
    private array $postsById = [];

    private int $postByIdSelectCount = 0;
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
        $this->postsById = [
            1 => [
                'post_id' => 1,
                'post_slug' => 'alpha',
                'post_title' => 'Post 1',
            ],
        ];
        $this->postByIdSelectCount = 0;
        $this->updateCount = 0;
    }

    public function postByIdSelectCount(): int
    {
        return $this->postByIdSelectCount;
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

        if (str_contains($query, 'FROM posts p') && str_contains($query, 'WHERE p.id =')) {
            $this->postByIdSelectCount++;
            $id = $this->extractFirstScalar($bindValues);
            if (!is_int($id) && !is_string($id)) {
                return [];
            }

            $row = $this->postsById[(int) $id] ?? null;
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
        if (str_contains($query, 'UPDATE posts')) {
            $this->updateCount++;
            $values = array_values(array_filter(
                is_array($bindValues) ? $bindValues : [],
                static fn(mixed $value): bool => is_int($value) || is_string($value)
            ));
            $newSlug = $values[0] ?? null;
            $postId = $values[1] ?? null;
            if ((is_string($newSlug) || is_int($newSlug)) && (is_int($postId) || is_string($postId))) {
                $this->postsById[(int) $postId]['post_slug'] = (string) $newSlug;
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
