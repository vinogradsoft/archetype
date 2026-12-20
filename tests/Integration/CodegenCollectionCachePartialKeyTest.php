<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\PartialKey\PartialKeyRegistry;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCachePartialKeyTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\PartialKey" interface="Test\Integration\PartialKeyRepository">
  <resultMap id="Post" type="Test\Integration\PartialKeyPost">
    <id property="tenantId" column="tenant_id"/>
    <id property="id" column="post_id"/>
    <collection property="comments" select="comments" column="{tenantId=tenant_id, postId=post_id}"
                cacheUsage="read_only" cacheRegion="posts.comments"/>
  </resultMap>
  <resultMap id="Comment" type="Test\Integration\PartialKeyComment" update="updateComment">
    <id property="id" column="id"/>
    <result property="tenantId" column="tenant_id"/>
    <result property="postId" column="post_id"/>
  </resultMap>
  <select id="posts" resultMap="Post">SELECT tenant_id, post_id FROM posts ORDER BY tenant_id, post_id</select>
  <select id="comments" resultMap="Comment">
    SELECT id, tenant_id, post_id FROM comments WHERE tenant_id = #{tenantId} AND post_id = #{postId}
  </select>
  <select id="findComment" resultMap="Comment">SELECT id, tenant_id, post_id FROM comments WHERE id = #{id}</select>
  <update id="updateComment">
    UPDATE comments
    <set>
      <if test="fields.tenantId">tenant_id = #{comment.tenantId},</if>
      <if test="fields.postId">post_id = #{comment.postId},</if>
    </set>
    WHERE id = #{comment.id}
  </update>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    public static function writes(): iterable
    {
        yield 'graph with snapshot' => [true, true];
        yield 'graph with lookup' => [true, false];
        yield 'statement with snapshot' => [false, true];
        yield 'statement with lookup' => [false, false];
    }

    /** @dataProvider writes */
    public function testOnlyWrittenComponentsContributeToTheNewCollectionKey(bool $graph, bool $managed): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (tenant_id INTEGER, post_id INTEGER, PRIMARY KEY (tenant_id, post_id))');
        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, tenant_id INTEGER, post_id INTEGER)');
        $db->insert('INSERT INTO posts VALUES (7, 1), (7, 2), (8, 2)');
        $db->insert('INSERT INTO comments VALUES (10, 7, 1)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $logger = new StatisticsCacheLogger();
        $reader = PartialKeyRegistry::create($clients, new SessionContext(), $cache);
        $writer = PartialKeyRegistry::create($clients, new SessionContext(), $cache, $logger);
        $reader->posts();
        $relation = PartialKeyPost::class . '::comments';
        $old = ['tenantId' => 7, 'postId' => 1];
        $new = ['tenantId' => 7, 'postId' => 2];
        $unsaved = ['tenantId' => 8, 'postId' => 2];
        foreach ([$old, $new, $unsaved] as $key) {
            self::assertTrue($reader->containsCollection($relation, $key));
        }

        $comment = $managed ? $writer->findComment(10) : new PartialKeyComment();
        $comment->id = 10;
        $comment->tenantId = 8;
        $comment->postId = 2;
        $sql = [];
        $db->setLogger(static function (string $kind) use (&$sql): void {
            $sql[] = $kind;
        });
        if ($graph) {
            $writer->updateGraph($comment, ['postId' => true]);
        } else {
            $writer->updateComment($comment, ['postId' => true]);
        }
        self::assertSame($managed ? ['update'] : ['select', 'update'], $sql);
        self::assertSame([['tenant_id' => 7, 'post_id' => 2]], $db->select('SELECT tenant_id, post_id FROM comments'));
        self::assertSame(8, $comment->tenantId);
        self::assertSame(2, $logger->summary()['evictions']);
        self::assertFalse($reader->containsCollection($relation, $old));
        self::assertFalse($reader->containsCollection($relation, $new));
        self::assertTrue($reader->containsCollection($relation, $unsaved));
    }
}

interface PartialKeyRepository
{
    /** @return PartialKeyPost[] */
    public function posts(): array;

    /** @return PartialKeyComment[] */
    public function comments(int $tenantId, int $postId): array;

    public function findComment(int $id): ?PartialKeyComment;

    public function updateComment(PartialKeyComment $comment, array $fields): int;
}

final class PartialKeyPost
{
    public int $tenantId;
    public int $id;
    /** @var PartialKeyComment[] */
    public array $comments = [];
}

final class PartialKeyComment
{
    public int $id;
    public int $tenantId;
    public int $postId;
}
