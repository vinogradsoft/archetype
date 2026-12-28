<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleWriteMapObjectWhereCache\Comment;
use Archetype\Codegen\Post\ExampleWriteMapObjectWhereCache\ExampleWriteMapObjectWhereCacheRegistry as Registry;
use Archetype\Codegen\Post\ExampleWriteMapObjectWhereCache\MoveRegistry;
use Archetype\Codegen\Post\ExampleWriteMapObjectWhereCache\Post;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\CollectionCacheFixture;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheWriteMapObjectWhereRuntimeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $xml = file_get_contents($root . '/tests/fixtures/xml/codegen/codegen-post-select-collection-cache-write-map-object-where.xml');
        // A collection of IDs can serve a hit only when its target rows are also available.
        $withTargets = str_replace(
            ['<mapper ', 'cacheUsage="read_only"', 'id="CommentMap"'],
            ['<mapper classPrefix="Move" ', 'cacheUsage="read_write"', 'id="CommentMap" cacheUsage="read_write" cacheRegion="move.comments"'],
            $xml
        );
        foreach ([$xml, $withTargets] as $source) {
            $mapping = (new MappingCompiler())->compileXml($source);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
        }
    }

    public static function moves(): iterable
    {
        foreach (['direct', 'graph'] as $method) {
            foreach (['immediate', 'commit', 'rollback'] as $mode) {
                yield $method . ' ' . $mode => [$method, $mode];
            }
        }
    }

    /** @dataProvider moves */
    public function testWhereAliasSuppliesBothTheSqlAndThePreviousCollectionKey(string $method, string $mode): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $db->insert("INSERT INTO posts VALUES (1, 7, 'One'), (2, 7, 'Two'), (3, 7, 'Three')");
        $db->insert("INSERT INTO comments VALUES (10, 1, 'A'), (20, 2, 'B'), (30, 3, 'C')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $registry = $mode === 'immediate' ? Registry::class : MoveRegistry::class;
        $read = static function () use ($clients, $cache, $registry): array {
            $posts = $registry::create($clients, new SessionContext(), $cache)->findPostsByUser(7);
            return array_map(static fn(Post $post) => array_column($post->comments, 'id'), $posts);
        };
        $original = [[10], [20], [30]];
        self::assertSame($original, $read());

        $writer = $registry::create($clients, new SessionContext(), $cache);
        $region = $cache->getCollectionRegion('posts.comments.write-map-object-where');
        // containsCollection() deliberately bypasses cache reads in an open transaction.
        $contains = static fn(int $id) => $region->get(CollectionCacheFixture::key(Post::class . '::comments', ['postId' => $id])) !== null;
        self::assertSame([true, true, true], array_map($contains, [1, 2, 3]));
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $params) use (&$calls): void {
            $calls[] = [$sql, $params];
        });
        $comment = new Comment();
        $comment->id = 10;
        $comment->oldPostId = 1;
        $comment->postId = 2;
        $comment->body = 'moved';
        $tx = $db->getTransactionManager();
        if ($mode !== 'immediate') {
            $tx->beginTransaction();
        }
        if ($method === 'graph') {
            $writer->updateGraph($comment);
        } else {
            self::assertSame(1, $writer->updateComment($comment));
        }
        self::assertCount(1, $calls);
        self::assertStringContainsString('AND post_id = :comment__old_post_id', $calls[0][0]);
        self::assertSame([
            'comment__body' => 'moved', 'comment__post_id' => 2, 'comment__id' => 10, 'comment__old_post_id' => 1,
        ], $calls[0][1]);
        if ($mode !== 'immediate') {
            self::assertSame([true, true, true], array_map($contains, [1, 2, 3]));
            self::assertTrue($mode === 'commit' ? $tx->commit() : $tx->rollBack());
        }

        $rolledBack = $mode === 'rollback';
        self::assertSame([$rolledBack, $rolledBack, true], array_map($contains, [1, 2, 3]));
        $calls = [];
        self::assertSame($rolledBack ? $original : [[], [10, 20], [30]], $read());
        self::assertCount($mode === 'immediate' ? 4 : ($rolledBack ? 1 : 3), $calls);
        self::assertSame($rolledBack ? 1 : 2, $db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
    }
}
