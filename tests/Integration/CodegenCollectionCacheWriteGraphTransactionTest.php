<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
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
use Archetype\Codegen\Post\ExampleNestedCache\LookupCommentsRegistry;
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
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\SqliteCacheFixture;
use Test\Support\GeneratedClasses;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheWriteGraphTransactionTest extends TestCase
{
    use SqliteCacheFixture;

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
        $xml = file_get_contents($root . '/tests/fixtures/xml/codegen/codegen-post-select-collection-cache.xml');
        $lookup = str_replace(
            ['<mapper ', 'lookup="cache"'],
            ['<mapper classPrefix="LookupComments" ', 'lookup="primaryKey"'],
            $xml,
        );
        $mapping = (new MappingCompiler())->compileXml($lookup);
        self::assertSame('findCommentById', $mapping->cache->collectionReads->lookups[Post::class . '::comments']->statementId);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $this->setUpCache();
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
        yield 'delete with snapshot' => ['delete', true];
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
        self::assertSame($managed ? [$operation] : ['select', $operation], $this->sql);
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

    public static function commentReaders(): iterable
    {
        yield 'technical' => [ExampleNestedCacheRegistry::class];
        yield 'public' => [LookupCommentsRegistry::class];
    }

    public function testDirectParentWriteLeavesTheOwnedChildForFlush(): void
    {
        $this->seedPosts();
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\DirectParent" interface="Test\Integration\DirectParentWriter">
              <resultMap id="Comment" type="Archetype\Codegen\Post\ExampleNestedCache\Comment" update="editComment">
                <id property="id" column="id"/>
                <result property="body" column="body"/>
              </resultMap>
              <resultMap id="Post" type="Archetype\Codegen\Post\ExampleNestedCache\Post" update="editPost">
                <id property="id" column="id"/>
                <result property="title" column="title"/>
                <collection property="comments" select="comments" column="id" resultMap="Comment" ownership="owned"/>
              </resultMap>
              <select id="post" resultMap="Post">SELECT id, title FROM posts WHERE id=#{id}</select>
              <select id="comments" resultMap="Comment">SELECT id, body FROM comments WHERE post_id=#{postId}</select>
              <update id="editPost">UPDATE posts SET title=#{post.title} WHERE id=#{post.id}</update>
              <update id="editComment">UPDATE comments SET body=#{comment.body} WHERE id=#{comment.id}</update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $context = new SessionContext();
        $mapper = $mapping->symbols->registry::create($this->clients, $context);
        $registry = new MapperRegistry([Post::class => $mapper, Comment::class => $mapper], $context);
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $post = $mapper->post(1);
        $post->title = 'new';
        $post->comments[0]->body = 'pending';
        $this->recordSql();
        $mapper->editPost($post);
        self::assertSame(['update'], $this->sql);
        self::assertSame(['title' => 'new'], $context->snapshotMap->get(Post::class, '1'));
        self::assertSame(['body' => 'first'], $context->snapshotMap->get(Comment::class, '10'));
        $work->flush();
        $work->flush();
        self::assertSame(['update', 'update'], $this->sql);
        self::assertSame('pending', $this->db->select('SELECT body FROM comments WHERE id=10')[0]['body']);
        $post->comments[0]->body = 'cascade';
        $mapper->updateGraph($post);
        self::assertSame('cascade', $this->db->select('SELECT body FROM comments WHERE id=10')[0]['body']);
    }

    public static function commentUpdates(): iterable
    {
        foreach (self::commentReaders() as $mode => [$factory]) {
            foreach (['flush', 'twice', 'graph', 'direct'] as $operation) {
                yield "$mode $operation" => [$factory, $operation];
            }
        }
    }

    /** @dataProvider writes */
    public function testLookupAndUpdateObserversCannotRedirectTheEvictionAwayFromTheBoundOwner(bool $graph): void
    {
        $this->seedPosts();
        $context = new SessionContext();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, $context, $this->cache);
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        $context->snapshotMap->put(Comment::class, '10', ['body' => $comment->body]);
        $comment->postId = 2;
        $this->db->setLogger(function (string $kind) use ($comment): void {
            $this->sql[] = $kind;
            $comment->postId = $kind === 'select' ? 3 : 2;
        });
        if ($graph) {
            $mapper->updateGraph($comment);
        } else {
            $mapper->updateComment($comment);
        }
        $this->db->setLogger(null);
        self::assertSame(['select', 'update'], $this->sql);
        self::assertSame(3, $this->db->select('SELECT post_id FROM comments WHERE id=10')[0]['post_id']);
        self::assertSame(3, $context->snapshotMap->get(Comment::class, '10')['postId'] ?? null);
        self::assertSame(2, $comment->postId);
        $relation = Post::class . '::comments';
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 1]));
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 2]));
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 3]));
        $fresh = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
        self::assertSame([10, 30], array_column($fresh->findPostsByUser(7)[2]->comments, 'id'));
    }

    /** @dataProvider writes */
    public function testAnOwnerLookupCannotRedirectTheUpdateToAnotherId(bool $graph): void
    {
        $this->seedPosts();
        $context = new SessionContext();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, $context, $this->cache);
        $comment = $mapper->findPostsByUser(7)[0]->comments[0];
        $context->snapshotMap->put(Comment::class, '10', ['body' => $comment->body]);
        $this->db->setLogger(function (string $kind) use ($comment): void {
            $this->sql[] = $kind;
            $comment->id = 20;
        });
        try {
            $graph ? $mapper->updateGraph($comment) : $mapper->updateComment($comment);
            self::fail('The owner lookup redirected a write to a different ID.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        $this->db->setLogger(null);
        self::assertSame(['select'], $this->sql);
        self::assertSame('second', $this->db->select('SELECT body FROM comments WHERE id=20')[0]['body']);
    }

    /** @dataProvider commentReaders */
    public function testOldOwnerReadGoesToSqlOnceAndLeavesAnotherPendingEditIntact(string $factory): void
    {
        $this->seedPosts();
        $context = new SessionContext();
        $mapper = $factory::create($this->clients, $context, $this->cache);
        $work = new UnitOfWork(new MapperRegistry([Comment::class => $mapper], $context), $this->db->getTransactionManager());
        $posts = $mapper->findPostsByUser(7);
        $comment = $posts[0]->comments[0];
        $other = $posts[1]->comments[0];
        $other->body = 'pending';
        // The instance is in L1, but its snapshot cannot prove the previous owner.
        $context->snapshotMap->put(Comment::class, '10', ['body' => $comment->body]);
        $comment->postId = 2;
        $this->recordSql();
        self::assertSame(1, $mapper->updateComment($comment));
        self::assertSame(['select', 'update'], $this->sql);
        self::assertSame($comment, $context->identityMap->get(Comment::class, '10'));
        self::assertSame(['body' => 'first', 'postId' => 2], $context->snapshotMap->get(Comment::class, '10'));
        self::assertSame($other, $context->identityMap->get(Comment::class, '20'));
        self::assertNotSame('pending', $context->snapshotMap->get(Comment::class, '20')['body']);
        $comment->postId = 3;
        $mapper->updateComment($comment);
        $work->flush();
        $work->flush();
        self::assertSame(['select', 'update', 'update', 'update'], $this->sql);
        self::assertSame(3, $this->db->select('SELECT post_id FROM comments WHERE id=10')[0]['post_id']);
        self::assertSame('pending', $this->db->select('SELECT body FROM comments WHERE id=20')[0]['body']);
    }

    /** @dataProvider commentUpdates */
    public function testCollectionLookupDoesNotDecideWhetherToTrackAWrite(string $factory, string $operation): void
    {
        $this->seedPosts();
        $context = new SessionContext();
        $mapper = $factory::create($this->clients, $context, $this->cache);
        $work = new UnitOfWork(new MapperRegistry([Comment::class => $mapper], $context), $this->db->getTransactionManager());
        $posts = $mapper->findPostsByUser(7);
        $comment = $posts[0]->comments[0];
        $other = $posts[1]->comments[0];
        $before = ['postId' => 1, 'body' => 'first'];
        self::assertSame($before, $context->snapshotMap->get(Comment::class, '10'));
        $comment->postId = 2;
        $this->recordSql();
        match ($operation) {
            'graph' => $mapper->updateGraph($comment),
            'direct' => $mapper->updateComment($comment),
            default => $work->flush(),
        };
        $moved = ['postId' => 2, 'body' => 'first'];
        self::assertSame($moved, $context->snapshotMap->get(Comment::class, '10'));
        self::assertSame($comment, $context->identityMap->get(Comment::class, '10'));
        if ($operation !== 'flush') {
            $work->flush();
        }
        self::assertSame(['update'], $this->sql);
        self::assertSame($moved, $context->snapshotMap->get(Comment::class, '10'));
        $relation = Post::class . '::comments';
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 1]));
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 2]));
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 3]));

        // Checking the untouched collection loads its row by ID.
        self::assertSame(['update', 'select'], $this->sql);
        $this->sql = [];
        $other->body = 'pending';
        $comment->body = 'next';
        $work->flush();
        $work->flush();
        self::assertSame(['update', 'update'], $this->sql);
        self::assertSame($other, $context->identityMap->get(Comment::class, '20'));
        self::assertSame(['postId' => 2, 'body' => 'next'], $context->snapshotMap->get(Comment::class, '10'));
        self::assertSame([2, 2, 3], array_column($this->db->select('SELECT post_id FROM comments ORDER BY id'), 'post_id'));
        $fresh = $factory::create($this->clients, new SessionContext(), $this->cache)->findPostsByUser(7);
        self::assertSame([], $fresh[0]->comments);
        self::assertSame(['next', 'pending'], array_column($fresh[1]->comments, 'body'));
    }

    public function testDirectMoveUpdatesOnlyTheChangedSnapshotAndRollbackRestoresIt(): void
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
        self::assertSame(['postId' => 2, 'body' => 'first'], $snapshots->get(Comment::class, '10'));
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
            self::assertSame(['postId' => null], $snapshots->get(GuardedComment::class, '10'));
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
        $comment->body = null;
        self::assertSame(1, $mapper->updateComment($comment, ['body' => false]));
        self::assertSame(['postId' => 1, 'body' => null], $snapshots->get(GuardedComment::class, '10'));
        self::assertSame(['post_id' => 1, 'body' => null], $this->db->select('SELECT post_id, body FROM comments WHERE id=10')[0]);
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
        $this->recordSql();
        self::assertSame(1, $mapper->deleteComment(10));
        self::assertSame(['delete'], $this->sql);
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

    public function testGraphInsertEvictsAnUnprovenJoinOnceAtCommit(): void
    {
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $mapper = ExampleLinkCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $user = new User();
        MapperHelper::assignKey($user, 'id', 7);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->insertGraph($user);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->regionSummary('users.projects')['regionEvictions']);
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
    <collection property="comments" select="comments" column="post_id" keyComparison="exactInteger" cacheUsage="read_only" cacheRegion="posts.comments"/>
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

interface DirectParentWriter
{
    public function post(int $id): Post;

    /** @return Comment[] */
    public function comments(int $postId): array;

    public function editPost(Post $post): void;

    public function editComment(Comment $comment): void;
}
