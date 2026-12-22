<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\L2CacheLogger;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleBatchCollectionCache\ExampleBatchCollectionCacheRegistry;
use Archetype\Codegen\Post\ExampleLazyCollectionCache\ExampleLazyCollectionCacheRegistry;
use Archetype\Codegen\Post\ExampleTargetEntityCollectionCache\ExampleTargetEntityCollectionCacheRegistry;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheTransactionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['target-entity', 'batch', 'lazy'] as $suffix) {
            $mapping = (new MappingCompiler())->compileFile(
                $root . "/tests/fixtures/xml/codegen/codegen-post-select-collection-cache-{$suffix}.xml",
            );
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
        }
    }

    public function testLazyArrayObjectLoadsOnOffsetAccessAndReusesManagedItems(): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $db->insert("INSERT INTO posts VALUES (1, 7, 'Post')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ExampleLazyCollectionCacheRegistry::create($clients, new SessionContext());
        $items = $mapper->findPostsByUser(7)[0]->comments;
        $error = null;
        try {
            $items->count();
        } catch (\PDOException $failure) {
            $error = $failure;
        }
        self::assertNotNull($error);
        self::assertStringContainsString('comments', $error->getMessage());

        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $db->insert("INSERT INTO comments VALUES (10, 1, 'saved')");
        $existing = $mapper->findCommentsByPost(1)[0];
        $existing->body = 'local';
        self::assertTrue(isset($items[0]));
        self::assertSame($existing, $items[0]);
        $db->insert("INSERT INTO comments VALUES (11, 1, 'new')");
        self::assertSame([$existing], $items->getArrayCopy());
    }

    public static function modes(): iterable
    {
        foreach ([
            'eager' => ExampleTargetEntityCollectionCacheRegistry::class,
            'batch' => ExampleBatchCollectionCacheRegistry::class,
            'lazy' => ExampleLazyCollectionCacheRegistry::class,
        ] as $mode => $registry) {
            yield $mode => [$registry];
        }
    }

    public function testLazyCollectionFirstOpenedInASavepointReloadsAfterRollback(): void
    {
        [$db, $cache] = $this->collection(ExampleLazyCollectionCacheRegistry::class);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapper = ExampleLazyCollectionCacheRegistry::create($clients, new SessionContext(), $cache);
        $post = $mapper->findPostsByUser(7)[0];
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $db->update("UPDATE comments SET body = 'uncommitted'");
        $db->insert("INSERT INTO comments VALUES (11, 1, 'transient')");
        self::assertCount(2, $post->comments);
        self::assertSame('uncommitted', $post->comments[0]->body);
        $tx->rollBack();
        self::assertCount(1, $post->comments);
        self::assertSame('saved', $post->comments[0]->body);
        $tx->commit();
        self::assertCount(1, $post->comments);
    }

    public static function reads(): iterable
    {
        foreach (self::modes() as $mode => [$registry]) {
            yield "{$mode} cold" => [$registry, false];
            yield "{$mode} warm" => [$registry, true];
        }
    }

    /** @return array{PdoClient, ArrayL2CacheFactory, \Closure} */
    private function collection(string $registry): array
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $db->insert("INSERT INTO posts VALUES (1, 7, 'Post')");
        $db->insert("INSERT INTO comments VALUES (10, 1, 'saved')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $read = static function (?L2CacheLogger $logger = null) use ($registry, $clients, $cache): array {
            $mapper = $registry::create($clients, new SessionContext(), $cache, $logger);
            $items = $mapper->findPostsByUser(7)[0]->comments;
            $bodies = [];
            foreach ($items as $item) {
                $bodies[] = $item->body;
            }
            return $bodies;
        };

        return [$db, $cache, $read];
    }

    /** @dataProvider modes */
    public function testCollectionHitCannotPutBackAnEvictedTargetOrExtendItsLifetime(string $registry): void
    {
        [$db, $cache, $read] = $this->collection($registry);
        self::assertSame(['saved'], $read());

        $key = null;
        $puts = [];
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('put')->willReturnCallback(static function (string $name) use (&$puts): void {
            $puts[] = $name;
        });
        $region = $cache->getEntityRegion('comments.entity');
        $logger->method('hit')->willReturnCallback(
            static function (string $name, string $entryKey) use (&$key, $region, $db): void {
                if ($name === 'comments.entity') {
                    // A writer commits and evicts after the reader fetched its copy.
                    $db->update("UPDATE comments SET body = 'changed' WHERE id = 10");
                    $region->evict($entryKey);
                    $key = $entryKey;
                }
            },
        );
        self::assertSame(['saved'], $read($logger));
        self::assertIsString($key);
        self::assertSame(['changed'], $read());
        self::assertSame([], $puts);
        self::assertSame(['changed'], $read());
    }

    /** @dataProvider modes */
    public function testMissingTargetAllowsTheCollectionToRebuildItsIds(string $registry): void
    {
        [$db, $cache, $read] = $this->collection($registry);
        $collectionKey = null;
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('put')->willReturnCallback(
            static function (string $name, string $key) use (&$collectionKey): void {
                if ($name === 'posts.comments') {
                    $collectionKey = $key;
                }
            },
        );
        self::assertSame(['saved'], $read($logger));
        $db->delete('DELETE FROM comments WHERE id = 10');
        $db->insert("INSERT INTO comments VALUES (11, 1, 'new')");
        $cache->getEntityRegion('comments.entity')->evict('10');
        self::assertSame(['new'], $read());
        $entry = $cache->getCollectionRegion('posts.comments')->get($collectionKey);
        self::assertSame([['id' => 11]], $entry['ids']);
        self::assertSame(['new'], $read());
    }

    public static function inconsistentEntries(): iterable
    {
        foreach (self::modes() as $mode => [$registry]) {
            foreach (['rows', 'bare entity', 'inconsistent key', 'missing id'] as $shape) {
                yield "{$mode}, {$shape}" => [$registry, $shape];
            }
        }
    }

    /** @dataProvider inconsistentEntries */
    public function testUnverifiedCacheDataCannotSubstituteADifferentEntity(string $registry, string $shape): void
    {
        [, $cache, $read] = $this->collection($registry);
        $collectionKey = null;
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('put')->willReturnCallback(
            static function (string $region, string $key) use (&$collectionKey): void {
                if ($region === 'posts.comments') {
                    $collectionKey = $key;
                }
            },
        );
        self::assertSame(['saved'], $read($logger));

        $row = ['id' => 20, 'post_id' => 2, 'body' => 'other post'];
        $entities = $cache->getEntityRegion('comments.entity');
        $entry = $entities->get('10');
        self::assertIsArray($entry);
        $entry['row'] = $row;
        $entry['meta']['id'] = ['id' => 20];
        if ($shape === 'rows') {
            $cache->getCollectionRegion('posts.comments')->put($collectionKey, ['rows' => [$row]], 0);
        } else {
            if ($shape === 'bare entity') {
                unset($entry['meta']);
            } elseif ($shape === 'missing id') {
                unset($entry['meta']['id']);
            }
            $entities->put('10', $entry, 0);
        }

        self::assertSame(['saved'], $read());
        self::assertSame(['saved'], $read());
    }

    /** @dataProvider reads */
    public function testCollectionBypassesCacheUntilEndOfTransaction(string $registry, bool $warm): void
    {
        [$db, , $read] = $this->collection($registry);
        if ($warm) {
            self::assertSame(['saved'], $read());
        }
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        try {
            $db->update("UPDATE comments SET body = 'pending' WHERE id = 10");
            $db->insert("INSERT INTO comments VALUES (11, 1, 'new')");
            self::assertSame(['pending', 'new'], $read());
        } finally {
            $tx->rollBack();
        }
        self::assertSame(['saved'], $read());
        self::assertSame(['saved'], $read());
    }
}
