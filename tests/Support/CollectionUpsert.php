<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Cache\L2CacheFactory;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\Upsert\Comment;
use Archetype\Codegen\Post\Upsert\Post;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\SessionContext;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\Assert;

/** The writer and reader share regions but never a SessionContext. */
final class CollectionUpsert
{
    public const string RELATION = Post::class . '::comments';

    public static function seed(ClientRegistry $clients): void
    {
        $db = $clients->get('default');
        $db->update('CREATE TEMPORARY TABLE posts (org_id INT, id INT, PRIMARY KEY (org_id, id))');
        $db->update('CREATE TEMPORARY TABLE comments (
            org_id INT NOT NULL, id INT NOT NULL, post_id INT, body VARCHAR(40) NOT NULL,
            PRIMARY KEY (org_id, id), UNIQUE (org_id, body)
        )');
        $db->insert('INSERT INTO posts VALUES (7, 1), (7, 2), (7, 3), (8, 1), (8, 2)');
        $db->insert("INSERT INTO comments VALUES (7, 10, 1, 'first'), (7, 20, 2, 'second'), (8, 10, 1, 'first')");
    }

    public static function registry(string $name, array $changes = [], ?SqlDialect $dialect = null): string
    {
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/codegen/codegen-collection-upsert.xml'));
        $xml = strtr($xml, ['<mapper ' => '<mapper classPrefix="' . $name . '" '] + $changes);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry;
    }

    public static function ids(object $reader, int $orgId = 7): array
    {
        return array_map(static fn(Post $post) => array_column($post->comments, 'id'), $reader->posts($orgId));
    }

    /** The unique body picks ID 10 while the proposed ID is 99, including on MySQL with a different declared target. */
    public static function checkAlternateKey(ClientRegistry $clients, L2CacheFactory $read, L2CacheFactory $write): void
    {
        $db = $clients->get('default');
        $dialect = $db->providerCapabilities()->dialect;
        $mysql = $dialect === SqlDialect::MySql || $dialect === SqlDialect::MariaDb;
        $registry = self::registry('ByBody' . $dialect->name, [
            'insert="put"' => 'cacheUsage="read_write" cacheRegion="upsert.entities" insert="put"',
            'lookup="cache"' => 'lookup="primaryKey"',
            'upsert="pg" upsertConflict="org_id,id"' => $mysql
                ? 'upsert="mysql" upsertConflict="org_id,id"' : 'upsert="pg" upsertConflict="org_id,body"',
            'upsertUpdate="post_id,body"' => 'upsertUpdate="post_id"',
        ], $dialect);
        $reader = static fn() => $registry::create($clients, new SessionContext(), $read);
        $key = ['org_id' => 7, 'id' => 10];
        $params = ['orgId' => 7, 'postId' => 1];
        Assert::assertSame(1, $reader()->byId(7, 10)->postId);
        Assert::assertSame([[10], [20], []], self::ids($reader()));
        Assert::assertSame([[10], []], self::ids($reader(), 8));
        $context = new SessionContext();
        $writer = $registry::create($clients, $context, $write);
        Assert::assertTrue($writer->containsEntity(Comment::class, $key));
        Assert::assertTrue($writer->containsCollection(self::RELATION, $params));
        Assert::assertTrue($writer->containsCollection(self::RELATION, ['orgId' => 7, 'postId' => 2]));
        $comment = clone $writer->byId(7, 10);
        $comment->id = 99;
        $comment->postId = 2;
        $tx = $db->getTransactionManager();
        foreach ([false, true] as $commit) {
            $calls = [];
            $db->setLogger(static function (string $kind, string $sql, ?array $values) use (&$calls): void {
                $calls[] = [$kind, $sql, $values];
            });
            $tx->beginTransaction();
            $writer->insertGraph($comment);
            Assert::assertTrue($commit ? $tx->commit() : $tx->rollBack());
            $db->setLogger(null);
            $sql = 'INSERT INTO comments (org_id, id, post_id, body) VALUES (:comment__orgId, :comment__id, :comment__postId, :comment__body)';
            $sql .= $mysql ? ' ON DUPLICATE KEY UPDATE post_id = VALUES(post_id)'
                : ' ON CONFLICT (org_id, body) DO UPDATE SET post_id = EXCLUDED.post_id';
            Assert::assertSame([['insert', $sql, [
                'comment__orgId' => 7, 'comment__id' => 99, 'comment__postId' => 2, 'comment__body' => 'first',
            ]]], $calls);
            Assert::assertNull($context->identityMap->get(Comment::class, IdentityKey::encode([99, 7])));
            Assert::assertNull($context->snapshotMap->get(Comment::class, IdentityKey::encode([99, 7])));
            Assert::assertSame(!$commit, $reader()->containsEntity(Comment::class, $key));
            Assert::assertSame(!$commit, $reader()->containsCollection(self::RELATION, $params));
            Assert::assertSame($commit ? 2 : 1, $writer->byId(7, 10)->postId);
            Assert::assertSame($commit ? [[], [10, 20], []] : [[10], [20], []], self::ids($reader()));
            Assert::assertSame([[10], []], self::ids($reader(), 8));
        }
        Assert::assertNull($writer->byId(7, 99));
    }
}
