<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleDynamicFieldsGuardedCache\ExampleDynamicFieldsGuardedCacheRegistry;
use Archetype\Codegen\Post\ExampleDynamicLookupCache\ExampleDynamicLookupCacheRegistry;
use Archetype\Codegen\Post\ExampleDynamicLookupCache\Post as LookupPost;
use Archetype\Codegen\Post\ExampleEmbeddableKeyCache\Comment as CompositeComment;
use Archetype\Codegen\Post\ExampleEmbeddableKeyCache\ExampleEmbeddableKeyCacheRegistry;
use Archetype\Codegen\Post\ExampleEmbeddableKeyCache\OwnerKey;
use Archetype\Codegen\Post\ExampleEmbeddableKeyCache\Post as CompositePost;
use Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\Comment as GuardedComment;
use Archetype\Codegen\Post\ExampleGraphFieldsGuardedCache\ExampleGraphFieldsGuardedCacheRegistry;
use Archetype\Codegen\Post\ExampleNestedCache\Comment;
use Archetype\Codegen\Post\ExampleNestedCache\ExampleNestedCacheRegistry;
use Archetype\Codegen\Post\ExampleNestedCache\Post;
use Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\ExampleOwnerDynamicGuardedCacheRegistry;
use Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache\Post as GuardedPost;
use Archetype\Codegen\Post\ExampleOwnerDynamicWhereCache\ExampleOwnerDynamicWhereCacheRegistry;
use Archetype\Codegen\Post\ExampleOwnerDynamicWhereCache\Post as WherePost;
use Archetype\Codegen\Post\ExampleQuotedCache\ExampleQuotedCacheRegistry;
use Archetype\Codegen\Post\ExampleWriteMapAliasWhereCache\Comment as QuotedComment;
use Archetype\Codegen\Post\ExampleWriteMapAliasWhereCache\Post as QuotedPost;
use Archetype\Codegen\Relations\ExampleLinkCache\ExampleLinkCacheRegistry;
use Archetype\Codegen\Relations\ExampleLinkCache\User;
use Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerCache\ExampleOrphanRemovalByOwnerCacheRegistry;
use Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerCache\User as ProjectOwner;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheWriteGraphTransactionTest extends TestCase
{
    private PdoClient $db;
    private ClientRegistry $clients;
    private ArrayL2CacheFactory $cache;
    private StatisticsCacheLogger $logger;
    /** @var list<string> */
    private array $sql = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        foreach ([
            'post-select-collection-cache',
            'post-select-collection-cache-quoted',
            'post-select-collection-cache-dynamic-lookup',
            'post-select-collection-cache-dynamic-fields-guarded',
            'post-select-collection-cache-embeddable-key',
            'post-select-collection-cache-graph-fields-guarded',
            'post-select-collection-cache-owner-dynamic-guarded',
            'post-select-collection-cache-owner-dynamic-where',
            'relation-link-collection-cache',
            'relation-orphan-removal-by-owner-collection-cache',
        ] as $fixture) {
            $mapping = (new MappingCompiler())->compileFile($root . "/tests/fixtures/xml/codegen/codegen-{$fixture}.xml");
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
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

    private function recordSql(): void
    {
        $this->db->setLogger(function (string $kind): void {
            $this->sql[] = $kind;
        });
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
        $owner = ExampleOwnerDynamicGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $target = ExampleGraphFieldsGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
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

    /** @dataProvider writes */
    public function testQuotedPhysicalKeyMoveWithSharedEntityAndCollectionCache(bool $graph): void
    {
        $this->seedPosts();
        $this->db->delete('DELETE FROM comments WHERE id != 10');
        $lists = function (?ArrayL2CacheFactory $cache): array {
            $reader = ExampleQuotedCacheRegistry::create($this->clients, new SessionContext(), $cache);
            return array_map(
                static fn(QuotedPost $post): array => array_column($post->comments, 'id'),
                $reader->findPostsByUser(7)
            );
        };
        $original = [[10], [], []];
        self::assertSame($original, $lists($this->cache));

        $tx = $this->db->getTransactionManager();
        $relation = QuotedPost::class . '::comments';
        foreach ([false, true] as $commit) {
            // No snapshot in the writer. Only the WHERE parameter identifies the previous owner.
            $writer = ExampleQuotedCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
            $comment = new QuotedComment();
            $comment->id = 10;
            $comment->oldPostId = 1;
            $comment->postId = 2;
            $comment->body = 'moved';
            $tx->beginTransaction();
            if ($graph) {
                $work = new UnitOfWork(new MapperRegistry([QuotedComment::class => $writer], $writer->sessionContext()), $tx);
                $work->persist($comment);
                $work->flush(FlushOptions::joinExisting());
            } else {
                $writer->updateComment($comment);
            }
            self::assertSame(2, $this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
            if ($commit) {
                $tx->commit();
            } else {
                $tx->rollBack();
            }
            foreach ([1, 2, 3] as $postId) {
                self::assertSame(!$commit || $postId === 3, $writer->containsCollection($relation, ['postId' => $postId]));
            }
            $expected = $commit ? [[], [10], []] : $original;
            self::assertSame($expected, $lists($this->cache));
            self::assertSame($expected, $lists(null));
        }
    }

    public static function keyChanges(): iterable
    {
        yield 'reparent with snapshot' => ['update', true];
        yield 'reparent with lookup' => ['update', false];
        yield 'delete with lookup' => ['delete', false];
    }

    /** @dataProvider writes */
    public function testMissingForeignKeyInManagedSnapshotUsesLookupBeforeUpdate(bool $graph): void
    {
        $this->seedPosts();
        $mapper = ExampleDynamicLookupCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        self::assertNull($mapper->snapshotEntity($comment)['postId']);
        $comment->postId = 2;

        $this->recordSql();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        if ($graph) {
            $mapper->updateGraph($comment, ['postId' => true]);
        } else {
            $mapper->updateComment($comment, ['postId' => true]);
        }
        self::assertSame(['select', 'update'], $this->sql);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(2, $this->logger->summary()['evictions']);
        $relation = LookupPost::class . '::comments';
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 1]));
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 2]));
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 3]));
    }

    /** @dataProvider writes */
    public function testIncompleteCompositeSnapshotIsReplacedByOneLookupRow(bool $graph): void
    {
        $this->seedPosts();
        $this->db->update('ALTER TABLE posts ADD COLUMN tenant_id INTEGER');
        $this->db->update('ALTER TABLE comments ADD COLUMN tenant_id INTEGER');
        $this->db->update('UPDATE posts SET tenant_id = id + 6');
        $this->db->update('UPDATE comments SET tenant_id = post_id + 6');
        $mapper = ExampleEmbeddableKeyCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $mapper->findPostsByUser(7);
        $relation = CompositePost::class . '::comments';
        $first = ['tenantId' => 7, 'postId' => 1];
        $second = ['tenantId' => 8, 'postId' => 2];
        $third = ['tenantId' => 9, 'postId' => 3];
        foreach ([$first, $second, $third] as $key) {
            self::assertTrue($mapper->containsCollection($relation, $key));
        }

        $snapshots = $mapper->sessionContext()->snapshotMap;
        $snapshots->put(CompositeComment::class, '10', ['tenant_id' => 9]);
        $comment = new CompositeComment();
        MapperHelper::assignKey($comment, 'id', 10);
        MapperHelper::assignKey($comment, 'ownerKey', new OwnerKey(8, 2));
        MapperHelper::assignKey($comment, 'body', 'moved');

        $this->recordSql();
        if ($graph) {
            $mapper->updateGraph($comment);
        } else {
            $mapper->updateComment($comment);
        }
        self::assertSame(['select', 'update'], $this->sql);
        self::assertSame(2, $this->logger->summary()['evictions']);
        self::assertFalse($mapper->containsCollection($relation, $first));
        self::assertFalse($mapper->containsCollection($relation, $second));
        self::assertTrue($mapper->containsCollection($relation, $third));
    }

    /** @dataProvider keyChanges */
    public function testGraphEvictsOnlyTheCapturedKeysAfterOuterCommit(string $operation, bool $managed): void
    {
        $this->seedPosts();
        $reader = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
        $writer = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $reader->findPostsByUser(7);
        $relation = Post::class . '::comments';
        foreach ([1, 2, 3] as $id) {
            self::assertTrue($reader->containsCollection($relation, ['postId' => $id]));
        }

        $comment = $managed ? $writer->findCommentsByPost(1)[0] : new Comment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'moved';
        $this->recordSql();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        if ($operation === 'delete') {
            $writer->deleteGraph($comment);
        } else {
            $writer->updateGraph($comment);
        }
        self::assertSame($managed ? ['update'] : ['select', $operation], $this->sql);
        $comment->postId = 3;
        self::assertTrue($tx->commit());
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());

        self::assertSame(2, $this->logger->summary()['evictions']);
        self::assertFalse($reader->containsCollection($relation, ['postId' => 1]));
        self::assertFalse($reader->containsCollection($relation, ['postId' => 2]));
        self::assertTrue($reader->containsCollection($relation, ['postId' => 3]));
    }

    /** @dataProvider writes */
    public function testSecondMoveEvictsTheActualOwnerAfterADirectWrite(bool $graph): void
    {
        $this->seedPosts();
        $reader = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
        $writer = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $comment = $writer->findPostsByUser(7)[0]->comments[0];
        $comment->postId = 2;
        self::assertSame(1, $writer->updateComment($comment));

        $reader->findPostsByUser(7);
        $relation = Post::class . '::comments';
        foreach ([1, 2, 3] as $id) {
            self::assertTrue($reader->containsCollection($relation, ['postId' => $id]));
        }

        $comment->postId = 3;
        if ($graph) {
            $writer->updateGraph($comment);
        } else {
            self::assertSame(1, $writer->updateComment($comment));
        }
        self::assertSame(3, $this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
        self::assertFalse($reader->containsCollection($relation, ['postId' => 2]));
        self::assertFalse($reader->containsCollection($relation, ['postId' => 3]));
        self::assertTrue($reader->containsCollection($relation, ['postId' => 1]));
    }

    public function testDirectMoveDiscardsOnlyTheChangedSnapshotAndRollbackRestoresIt(): void
    {
        $this->seedPosts();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        $before = $snapshots->get(Comment::class, '10');
        self::assertSame(1, $before['postId']);
        $other = $snapshots->get(Comment::class, '20');
        self::assertSame(2, $other['postId']);

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $comment->postId = 2;
        self::assertSame(1, $mapper->updateComment($comment));
        self::assertNull($snapshots->get(Comment::class, '10'));
        self::assertSame($other, $snapshots->get(Comment::class, '20'));
        self::assertTrue($tx->rollBack());
        self::assertSame($before, $snapshots->get(Comment::class, '10'));
        self::assertTrue($tx->commit());
        self::assertSame(0, $this->logger->summary()['evictions']);
    }

    public function testUnmatchedOwnerUpdateKeepsTheSnapshotAndBothCachedLists(): void
    {
        $this->seedPosts();
        $this->db->update('ALTER TABLE comments ADD COLUMN post_slug TEXT');
        $mapper = ExampleOwnerDynamicWhereCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $post = $mapper->findPostsByUser(7)[0];
        $before = $snapshots->get(WherePost::class, '1');
        self::assertSame('a', $before['slug']);
        foreach (['a', 'b'] as $slug) {
            self::assertTrue($mapper->containsCollection(WherePost::class . '::comments', ['postSlug' => $slug]));
        }
        $post->oldSlug = 'missing';
        $post->slug = 'b';
        self::assertSame(0, $mapper->updatePost($post, ['slug' => true]));
        self::assertSame($before, $snapshots->get(WherePost::class, '1'));
        self::assertSame(0, $this->logger->summary()['evictions']);
        foreach (['a', 'b'] as $slug) {
            self::assertTrue($mapper->containsCollection(WherePost::class . '::comments', ['postSlug' => $slug]));
        }
    }

    /** @dataProvider writes */
    public function testBodyOnlySnapshotCannotAuthorizeAMoveWithoutAnOldKeySource(bool $graph): void
    {
        $this->seedPosts();
        $mapper = ExampleGraphFieldsGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $comment = new GuardedComment();
        $comment->id = 10;
        $comment->postId = 1;
        $comment->body = 'edited';
        $mapper->updateGraph($comment, ['body' => true]);
        self::assertSame(['body' => 'edited'], $snapshots->get(GuardedComment::class, '10'));
        $this->assertMoveRejectedBeforeSql($mapper, $comment, $graph);
    }

    /** @dataProvider writes */
    public function testWriteOnlyDefaultDoesNotStandInForThePreviousOwner(bool $graph): void
    {
        $this->seedPosts();
        $mapper = ExampleDynamicFieldsGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        self::assertNull($comment->postId);
        $this->assertMoveRejectedBeforeSql($mapper, $comment, $graph);
    }

    private function assertMoveRejectedBeforeSql(object $mapper, object $comment, bool $graph): void
    {
        $comment->postId = 2;
        $this->recordSql();
        $failure = null;
        try {
            if ($graph) {
                $mapper->updateGraph($comment, ['postId' => true]);
            } else {
                $mapper->updateComment($comment, ['postId' => true]);
            }
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        self::assertSame([], $this->sql);
        self::assertNotNull($failure);
        self::assertStringContainsString('requires deterministic old-key source', $failure->getMessage());
        self::assertSame(1, $this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
    }

    /** @dataProvider writes */
    public function testExplicitlyNullOwnerInSnapshotAllowsAttachment(bool $graph): void
    {
        $this->seedPosts();
        $this->db->update('UPDATE comments SET post_id = NULL WHERE id = 10');
        $mapper = ExampleGraphFieldsGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $snapshots->put(GuardedComment::class, '10', ['postId' => null, 'body' => 'first']);
        $comment = new GuardedComment();
        $comment->id = 10;
        $comment->postId = 2;
        $comment->body = 'edited';
        if ($graph) {
            $mapper->updateGraph($comment, ['body' => true]);
        } else {
            $mapper->updateComment($comment, ['body' => true]);
        }
        self::assertSame(0, $this->logger->summary()['evictions']);

        if ($graph) {
            $mapper->updateGraph($comment, ['postId' => true]);
        } else {
            $mapper->updateComment($comment, ['postId' => true]);
        }
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertSame(2, $this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
    }

    public function testEquivalentKeyRepresentationsKeepTheSnapshotForTheNextMove(): void
    {
        $this->seedPosts();
        $mapper = ExampleGraphFieldsGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        self::assertSame(1, $comment->postId);
        $comment->postId = '1';
        self::assertSame(1, $mapper->updateComment($comment, ['postId' => true]));
        self::assertSame(1, $this->logger->summary()['evictions']);

        $comment->postId = 2;
        self::assertSame(1, $mapper->updateComment($comment, ['postId' => true]));
        self::assertSame(3, $this->logger->summary()['evictions']);
    }

    /** @dataProvider writes */
    public function testRemovingTheOwnerEvictsOnlyThePreviousList(bool $graph): void
    {
        $this->seedPosts();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        $comment->postId = null;
        $this->recordSql();
        if ($graph) {
            $mapper->updateGraph($comment);
        } else {
            self::assertSame(1, $mapper->updateComment($comment));
        }

        self::assertSame(['update'], $this->sql);
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertFalse($mapper->containsCollection(Post::class . '::comments', ['postId' => 1]));
        self::assertTrue($mapper->containsCollection(Post::class . '::comments', ['postId' => 2]));
        self::assertNull($this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
    }

    public function testAnUnsavedMoveDoesNotInvalidateTheSnapshotWhenOnlyBodyIsWritten(): void
    {
        $this->seedPosts();
        $mapper = ExampleGraphFieldsGuardedCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        $comment->postId = 2;
        $comment->body = 'edited';
        self::assertSame(1, $mapper->updateComment($comment, ['body' => true]));
        self::assertSame(1, $snapshots->get(GuardedComment::class, '10')['postId']);
        self::assertSame(1, $mapper->updateComment($comment, ['postId' => true]));
        self::assertSame(2, $this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
    }

    public function testDirectDeleteByIdDiscardsTheSnapshotUntilRollback(): void
    {
        $this->seedPosts();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $mapper->findPostsByUser(7);
        $before = $snapshots->get(Comment::class, '10');
        self::assertSame(1, $before['postId']);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(1, $mapper->deleteComment(10));
        self::assertNull($snapshots->get(Comment::class, '10'));
        self::assertTrue($tx->rollBack());
        self::assertSame($before, $snapshots->get(Comment::class, '10'));
        self::assertSame(0, $this->logger->summary()['evictions']);
    }

    public function testGraphDeleteRollbackPreservesOwnerAndTargetCollections(): void
    {
        $this->seedPosts();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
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
        $mapper = ExampleLinkCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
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
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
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
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $this->seedPosts();
        $mapper = \Test\Generated\CollectionInsert\CollectionInsertRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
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

    public function testRemovingOrphansByOwnerEvictsOnceOnlyAfterCommit(): void
    {
        $this->db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $this->db->insert('INSERT INTO projects VALUES (42, 7), (43, 8)');
        $mapper = ExampleOrphanRemovalByOwnerCacheRegistry::create(
            $this->clients, new SessionContext(), $this->cache, $this->logger,
        );
        $user = new ProjectOwner();
        MapperHelper::assignKey($user, 'id', 7);

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->removeOrphansByOwner($user, 'projects');
        self::assertSame([['id' => 43]], $this->db->select('SELECT id FROM projects'));
        self::assertTrue($tx->rollBack());
        self::assertCount(2, $this->db->select('SELECT id FROM projects'));
        self::assertSame(0, $this->logger->summary()['evictions']);

        $tx->beginTransaction();
        $mapper->removeOrphansByOwner($user, 'projects');
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->summary()['evictions']);
    }

    public function testReplacingLinksInsideRolledBackSavepointKeepsTheOwnerKey(): void
    {
        $this->db->update('CREATE TABLE user_projects (user_id INTEGER, project_id INTEGER)');
        $this->db->insert('INSERT INTO user_projects VALUES (7, 8)');
        $mapper = ExampleLinkCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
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
