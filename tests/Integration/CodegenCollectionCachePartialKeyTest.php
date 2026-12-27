<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCachePartialKeyTest extends TestCase
{
    private const string XML = <<<'XML'
<mapper namespace="Test\Generated\PartialKey" classPrefix="%s" interface="%s">
  <resultMap id="Post" type="Test\Integration\PartialKeyPost">
    <id property="tenantId" column="tenant_id"/>
    <id property="id" column="post_id"/>
    <collection property="comments" select="comments" column="{tenantId=tenant_id, postId=post_id}"
                keyComparison="exactInteger" cacheUsage="read_only" cacheRegion="posts.comments"/>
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
  <select id="findComment" resultMap="Comment" lookup="cache">SELECT id, tenant_id, post_id FROM comments WHERE id = #{id}</select>
  <update id="updateComment">
    UPDATE comments
    %s
    WHERE id = #{comment.id}
  </update>
</mapper>
XML;

    private const string MASKED = <<<'XML'
        <set>
          <if test="fields.tenantId">tenant_id = #{comment.tenantId},</if>
          <if test="fields.postId">post_id = #{comment.postId},</if>
        </set>
        XML;

    /** @var array<string, class-string> */
    private static array $registries;

    public static function setUpBeforeClass(): void
    {
        foreach ([
            'Masked' => self::MASKED,
            'PostOnly' => '<set><if test="fields.postId">post_id = #{comment.postId},</if></set>',
            'StaticMove' => 'SET post_id = #{comment.postId}',
        ] as $prefix => $set) {
            $interface = $prefix === 'StaticMove' ? StaticPartialKeyRepository::class : PartialKeyRepository::class;
            $mapping = (new MappingCompiler())->compileXml(sprintf(self::XML, $prefix, $interface, $set));
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            self::$registries[$prefix] = $mapping->symbols->registry;
        }
        $xml = strtr(sprintf(self::XML, 'BulkMove', BulkPartialKeyRepository::class, 'SET post_id = #{comment.postId}'), [
            'cacheUsage="read_only"' => 'cacheUsage="read_write" resultMap="Comment" ownership="owned"
                updateBatch="moveComments" updateBatchParam="items"',
            '</mapper>' => '<update id="moveComments" bulkParam="items">
                UPDATE comments SET post_id = #{items.postId} WHERE id = #{items.id}
            </update></mapper>',
        ]);
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        self::$registries['BulkMove'] = $mapping->symbols->registry;
    }

    public function testIndependentConditionsCannotProveWhichCompositeKeyWasWritten(): void
    {
        $set = <<<'XML'
            SET post_id = #{comment.postId}
            <if test="comment.tenantId == 9">, tenant_id = #{comment.tenantId}</if>
            XML;
        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches('/tenant_id.*fields\..*updateComment/');
        (new MappingCompiler())->compileXml(sprintf(self::XML, 'Conditional', StaticPartialKeyRepository::class, $set));
    }

    public static function writes(): iterable
    {
        foreach ([
            'partial' => ['Masked', ['postId' => true]],
            'column alias is not a field' => ['Masked', ['postId' => true, 'tenant_id' => true]],
            'field without assignment' => ['PostOnly', ['postId' => true, 'tenantId' => true]],
            'static subset' => ['StaticMove', null],
        ] as $name => [$variant, $mask]) {
            foreach (['graph', 'statement'] as $mode) {
                foreach (['snapshot', 'lookup'] as $source) {
                    yield "{$name} {$mode} with {$source}" => [$variant, $mask, $mode === 'graph', $source === 'snapshot'];
                }
            }
        }
        yield 'batch statement' => ['BulkMove', null, false, false];
        yield 'batch graph' => ['BulkMove', null, true, false];
    }

    /** @dataProvider writes */
    public function testOnlyWrittenComponentsContributeToTheNewCollectionKey(
        string $variant,
        ?array $mask,
        bool $graph,
        bool $managed,
    ): void {
        $registry = self::$registries[$variant];
        $args = $mask === null ? [] : [$mask];
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE posts (tenant_id INTEGER, post_id INTEGER, PRIMARY KEY (tenant_id, post_id))');
        $db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, tenant_id INTEGER, post_id INTEGER)');
        $db->insert('INSERT INTO posts VALUES (7, 1), (7, 2), (8, 2)');
        $db->insert('INSERT INTO comments VALUES (10, 7, 1)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $logger = new StatisticsCacheLogger();
        $reader = $registry::create($clients, new SessionContext(), $cache);
        $writer = $registry::create($clients, new SessionContext(), $cache, $logger);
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
        if ($variant === 'BulkMove') {
            $post = new PartialKeyPost();
            $post->id = 1;
            $post->tenantId = 7;
            $post->comments = [$comment];
            $graph ? $writer->updateGraph($post) : $writer->moveComments($post->comments);
        } elseif ($graph) {
            $writer->updateGraph($comment, ...$args);
        } else {
            $writer->updateComment($comment, ...$args);
        }
        self::assertSame($managed ? ['update'] : ['select', 'update'], $sql);
        self::assertSame([['tenant_id' => 7, 'post_id' => 2]], $db->select('SELECT tenant_id, post_id FROM comments'));
        self::assertSame(8, $comment->tenantId);
        $snapshot = $writer->sessionContext()->snapshotMap->get(PartialKeyComment::class, '10');
        $partial = $graph && $variant !== 'BulkMove' ? ['postId' => 2] : null;
        self::assertSame($managed ? ['tenantId' => 7, 'postId' => 2] : $partial, $snapshot);
        self::assertSame(2, $logger->summary()['evictions']);
        self::assertFalse($reader->containsCollection($relation, $old));
        self::assertFalse($reader->containsCollection($relation, $new));
        self::assertTrue($reader->containsCollection($relation, $unsaved));
        $fresh = $registry::create($clients, new SessionContext(), $cache);
        self::assertSame([[], [10], []], array_map(static fn($post) => array_column($post->comments, 'id'), $fresh->posts()));
    }
}

interface PartialKeyReads
{
    /** @return PartialKeyPost[] */
    public function posts(): array;

    /** @return PartialKeyComment[] */
    public function comments(int $tenantId, int $postId): array;

    public function findComment(int $id): ?PartialKeyComment;
}

interface StaticPartialKeyRepository extends PartialKeyReads
{
    public function updateComment(PartialKeyComment $comment): int;
}

interface BulkPartialKeyRepository extends StaticPartialKeyRepository
{
    public function moveComments(iterable $items): int;
}

interface PartialKeyRepository extends PartialKeyReads
{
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
