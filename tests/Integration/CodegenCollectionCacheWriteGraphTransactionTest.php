<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\Comment as GuardedComment;
use Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\ExampleGraphFieldsGuardedCacheRegistry;
use Archetype\Codegen\Post\ExampleNestedCache\Comment;
use Archetype\Codegen\Post\ExampleNestedCache\ExampleNestedCacheRegistry;
use Archetype\Codegen\Post\ExampleNestedCache\Post;
use Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\ExampleOwnerDynamicGuardedCacheRegistry;
use Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\Post as GuardedPost;
use Archetype\Codegen\Relations\ExampleLinkCache\ExampleLinkCacheRegistry;
use Archetype\Codegen\Relations\ExampleLinkCache\User;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheWriteGraphTransactionTest extends TestCase
{
    private PdoClient $db;
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;
    private StatisticsCacheLogger $logger;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            'post-select-collection-cache',
            'post-select-collection-cache-graph-fields-guarded',
            'post-select-collection-cache-owner-dynamic-guarded',
            'relation-link-collection-cache',
        ] as $fixture) {
            $ir = (new MapperXmlParser())->parseFile($root . "/tests/fixtures/xml/codegen/codegen-{$fixture}.xml");
            foreach ((new StubGenerator())->write($ir, $root . '/var/generated') as $file) {
                require_once $file;
            }
        }
    }

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
        $this->cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $this->logger = new StatisticsCacheLogger();
    }

    private function seedPosts(): void
    {
        $this->db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, slug TEXT, title TEXT)');
        $this->db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $this->db->insert("INSERT INTO posts VALUES (1, 7, 'a', 'One'), (2, 7, 'b', 'Two'), (3, 7, 'c', 'Three')");
        $this->db->insert("INSERT INTO comments VALUES (10, 1, 'first'), (20, 2, 'second'), (30, 3, 'third')");
    }

    public static function writes(): iterable
    {
        yield 'graph' => [true];
        yield 'statement' => [false];
    }

    /** @dataProvider writes */
    public function testDetachedPartialWriteChecksTheFieldMaskBeforeCommit(bool $graph): void
    {
        $this->seedPosts();
        $owner = ExampleOwnerDynamicGuardedCacheRegistry::create($this->clients, $this->cache, $this->logger);
        $target = ExampleGraphFieldsGuardedCacheRegistry::create($this->clients, $this->cache, $this->logger);
        $post = new GuardedPost();
        $post->id = 1;
        $post->slug = 'a';
        $post->title = 'changed';
        $comment = new GuardedComment();
        $comment->id = 10;
        $comment->postId = 1;
        $comment->body = 'edited';

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        if ($graph) {
            $owner->updateGraph($post, ['title' => true]);
            $target->updateGraph($comment, ['body' => true]);
        } else {
            $owner->updatePost($post, ['title' => true]);
            $target->updateComment($comment, ['body' => true]);
        }
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->regionSummary('posts.comments.owner-dynamic-guarded')['evictions']);
        self::assertSame(1, $this->logger->regionSummary('posts.comments.graph-fields-guarded')['evictions']);
        self::assertSame('changed', $this->db->select('SELECT title FROM posts WHERE id = 1')[0]['title']);
        self::assertSame('edited', $this->db->select('SELECT body FROM comments WHERE id = 10')[0]['body']);
    }

    public static function keyChanges(): iterable
    {
        yield 'reparent with snapshot' => ['update', true];
        yield 'reparent with lookup' => ['update', false];
        yield 'delete with lookup' => ['delete', false];
    }

    /** @dataProvider keyChanges */
    public function testGraphEvictsOnlyTheCapturedKeysAfterOuterCommit(string $operation, bool $managed): void
    {
        $this->seedPosts();
        $reader = ExampleNestedCacheRegistry::create($this->clients, $this->cache);
        $writer = ExampleNestedCacheRegistry::create($this->clients, $this->cache, $this->logger);
        $reader->findPostsByUser(7);
        $relation = Post::class . '::comments';
        foreach ([1, 2, 3] as $id) {
            self::assertTrue($reader->containsCollection($relation, ['postId' => $id]));
        }

        $comment = $managed ? $writer->findCommentsByPost(1)[0] : new Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'moved';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        if ($operation === 'delete') {
            $writer->deleteGraph($comment);
        } else {
            $writer->updateGraph($comment);
        }
        $comment->postId = 3;
        self::assertTrue($tx->commit());
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());

        self::assertSame(2, $this->logger->summary()['evictions']);
        self::assertFalse($reader->containsCollection($relation, ['postId' => 1]));
        self::assertFalse($reader->containsCollection($relation, ['postId' => 2]));
        self::assertTrue($reader->containsCollection($relation, ['postId' => 3]));
    }

    public function testGraphDeleteRollbackPreservesOwnerAndTargetCollections(): void
    {
        $this->seedPosts();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, $this->cache, $this->logger);
        $posts = $mapper->findPostsByUser(7);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $mapper->deleteGraph($posts[0]->comments[0]);
        self::assertTrue($tx->rollBack());
        $mapper->deleteGraph($posts[1]);
        self::assertTrue($tx->rollBack());

        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($mapper->containsCollection(Post::class . '::comments', ['postId' => 1]));
        self::assertTrue($mapper->containsCollection(Post::class . '::comments', ['postId' => 2]));
    }

    public function testGraphInsertEvictsTheAssignedKeyOnceAtCommit(): void
    {
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $mapper = ExampleLinkCacheRegistry::create($this->clients, $this->cache, $this->logger);
        $user = new User();
        MapperHelper::assignKey($user, 'id', 7);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->insertGraph($user);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->regionSummary('users.projects')['evictions']);
    }

    public function testGraphInsertSchedulesTheGeneratedKeyAfterAssignment(): void
    {
        $ir = (new MapperXmlParser())->parseString(<<<'XML'
<mapper namespace="Test\Generated\CollectionInsert" interface="Test\Integration\CollectionInsertWriter">
  <resultMap id="Comment" type="Archetype\Codegen\Post\ExampleNestedCache\Comment">
    <id property="id" column="id"/>
    <result property="postId" column="post_id"/>
  </resultMap>
  <resultMap id="Post" type="Archetype\Codegen\Post\ExampleNestedCache\Post" idStrategy="generated" insert="insertPost">
    <id property="id" column="post_id"/>
    <result property="title" column="title"/>
    <collection property="comments" select="comments" column="post_id" cacheUsage="read_only" cacheRegion="posts.comments"/>
  </resultMap>
  <select id="comments" resultMap="Comment">SELECT id, post_id FROM comments WHERE post_id = #{postId}</select>
  <insert id="insertPost">INSERT INTO posts (title) VALUES (#{post.title})</insert>
</mapper>
XML);
        foreach ((new StubGenerator())->write($ir, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $this->seedPosts();
        $mapper = \Test\Generated\CollectionInsert\CollectionInsertRegistry::create($this->clients, $this->cache, $this->logger);
        $post = new Post();
        $post->title = 'Fourth';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->insertGraph($post);
        self::assertSame(4, $post->id);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->regionSummary('posts.comments')['evictions']);
    }

    public function testReplacingLinksInsideRolledBackSavepointKeepsTheOwnerKey(): void
    {
        $this->db->update('CREATE TABLE user_projects (user_id INTEGER, project_id INTEGER)');
        $this->db->insert('INSERT INTO user_projects VALUES (7, 8)');
        $mapper = ExampleLinkCacheRegistry::create($this->clients, $this->cache, $this->logger);
        $user = new User();
        MapperHelper::assignKey($user, 'id', 7);

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $mapper->updateGraph($user);
        self::assertSame([], $this->db->select('SELECT * FROM user_projects'));
        self::assertTrue($tx->rollBack());
        self::assertTrue($tx->commit());
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertCount(1, $this->db->select('SELECT * FROM user_projects'));
    }
}

interface CollectionInsertWriter
{
    /** @return Comment[] */
    public function comments(int $postId): array;

    public function insertPost(Post $post): int;
}
