<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleGraphFieldsCache\Comment;
use Archetype\Codegen\Post\ExampleGraphFieldsCache\Post;
use Archetype\Codegen\Post\ExampleGraphFieldsCache\PostCollectionGraphFieldsCacheRepository;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Generated\CollectionSync\CollectionSyncRegistry;
use Test\Generated\CollectionSync\DeleteFromSnapshotRegistry;
use Test\Integration\Support\SqliteCacheFixture;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheConsistencyTest extends TestCase
{
    use SqliteCacheFixture;

    private string $path;
    private object $observer;
    private int $observerReads = 0;
    /** @var list<array{string, string, array|null}> */
    private array $sql = [];

    public static function setUpBeforeClass(): void
    {
        $source = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-post-select-collection-cache-graph-fields.xml');
        $xml = preg_replace(
            '/<mapper [^>]+>/',
            '<mapper namespace="Test\\Generated\\CollectionSync" interface="Test\\Integration\\CollectionSyncRepository">',
            $source,
        );
        $xml = str_replace(
            ['update="updateComment"', 'lookup="cache"', '</mapper>'],
            [
                'update="updateComment" delete="deleteComment" cacheUsage="read_write" cacheRegion="comments.entity"',
                'lookup="primaryKey"',
                <<<'XML'
  <delete id="deleteComment">DELETE FROM comments WHERE id = #{comment.id}</delete>
  <select id="owners" resultType="array" cacheTtl="300" cacheRegion="comments.owners">
    SELECT post_id FROM comments ORDER BY id
  </select>
</mapper>
XML,
            ],
            $xml,
        );
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $deletes = str_replace(
            ['<mapper ', ' lookup="primaryKey"'],
            ['<mapper classPrefix="DeleteFromSnapshot" ', ''],
            $xml,
        );
        GeneratedClasses::load((new StubGenerator())->generate((new MappingCompiler())->compileXml($deletes)));
    }

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'archetype-collections-');
        $access = new SqliteAccess([], 'sqlite:' . $this->path);
        $this->setUpCache($access);
        $this->db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $this->db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER CHECK (post_id < 4), body TEXT)');
        $this->db->insert("INSERT INTO posts VALUES (1, 7, 'one'), (2, 7, 'two'), (3, 7, 'three')");
        $this->db->insert("INSERT INTO comments VALUES (10, 1, 'first'), (20, 2, 'second'), (30, 3, 'third')");
        // The observer can read committed rows while the writer holds the query region.
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient($access, function (string $kind): void {
            if ($kind === 'select') {
                ++$this->observerReads;
            }
        }));
        $this->observer = CollectionSyncRegistry::create($clients, new SessionContext(), $this->cache);
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->sql[] = [$kind, preg_replace('/\s+/', ' ', trim($sql)), $params];
        });
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    private function session(): object
    {
        return CollectionSyncRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
    }

    public static function outcomes(): iterable
    {
        foreach (['direct', 'graph'] as $mode) {
            foreach (['commit', 'savepoint rollback', 'outer rollback', 'second write fails'] as $outcome) {
                yield "{$mode} {$outcome}" => [$mode === 'graph', $outcome];
            }
        }
    }

    /**
     * @group security
     * @dataProvider outcomes
     */
    public function testSameMoveWithAllRegionsAndManagedState(bool $graph, string $outcome): void
    {
        $warm = $this->session();
        self::assertSame([[10], [20], [30]], self::lists($warm));
        self::assertSame([1, 2, 3], array_column($warm->owners(), 'post_id'));
        $stamp = $this->cache->getQueryRevisions()->current('comments.owners');
        self::assertNotNull($stamp);
        $this->sql = [];
        $writer = $this->session();
        $first = $writer->findCommentById(10);
        $second = $writer->findCommentById(20);
        self::assertSame([], $this->sql);
        $this->assertState($writer, $first, 1, $stamp);

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $first->body = 'pending';
        self::move($writer, $graph, $first, 2);
        self::assertSame([[
            'update', 'UPDATE comments SET post_id = :comment__postId WHERE id = :comment__id',
            ['comment__postId' => 2, 'comment__id' => 10],
        ]], $this->sql);
        $this->assertState($writer, $first, 2, null);
        self::assertSame([2, 2, 3], array_column($writer->owners(), 'post_id'));
        self::assertSame(['update', 'select'], array_column($this->sql, 0));

        if ($outcome === 'second write fails') {
            try {
                self::move($writer, $graph, $second, 4);
                self::fail('The second update should violate the database constraint.');
            } catch (\PDOException $error) {
                self::assertStringContainsString('CHECK', $error->getMessage());
            }
            $this->assertState($writer, $first, 2, null);
            self::assertSame($second, $writer->sessionContext()->identityMap->get(Comment::class, '20'));
            self::assertSame(2, $writer->sessionContext()->snapshotMap->get(Comment::class, '20')['postId']);
        }

        $release = $outcome === 'commit' || $outcome === 'outer rollback';
        self::assertTrue($release ? $tx->commit() : $tx->rollBack());
        $this->assertState($writer, $first, $release ? 2 : 1, $release ? null : $stamp);
        $this->sql = [];
        self::assertTrue($outcome === 'outer rollback' ? $tx->rollBack() : $tx->commit());
        $commit = $outcome === 'commit';
        self::assertSame($graph && $commit ? ['select'] : [], array_column($this->sql, 0));
        $this->assertState($writer, $first, $commit ? 2 : 1, $stamp, $commit, $graph);
        self::assertSame(2, $first->postId);
        self::assertSame('pending', $first->body);

        $fresh = $this->session();
        $this->sql = [];
        $owners = $commit ? [2, 2, 3] : [1, 2, 3];
        self::assertSame($owners, array_column($fresh->owners(), 'post_id'));
        self::assertSame($commit ? ['select'] : [], array_column($this->sql, 0));
        $current = $fresh->findCommentById(10);
        self::assertNotSame($first, $current);
        self::assertSame($owners[0], $current->postId);
        self::assertSame('first', $current->body);
        self::assertCount($commit ? ($graph ? 1 : 2) : 0, $this->sql);
        $this->sql = [];
        self::assertSame($commit ? [[], [10, 20], [30]] : [[10], [20], [30]], self::lists($fresh));
        self::assertSame(array_fill(0, $commit ? 3 : 1, 'select'), array_column($this->sql, 0));
        self::assertSame($owners, array_column($this->db->select('SELECT post_id FROM comments ORDER BY id'), 'post_id'));
    }

    public static function writes(): iterable
    {
        yield 'direct' => [false];
        yield 'graph' => [true];
    }

    /** @dataProvider writes */
    public function testDeleteWithoutLookupKeepsTheSnapshotOwnerWhenTheEntityWasEdited(bool $graph): void
    {
        $writer = DeleteFromSnapshotRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $first = $writer->findPostsByUser(7)[0]->comments[0];
        $first->postId = 2;
        $this->sql = [];
        if ($graph) {
            $writer->deleteGraph($first);
        } else {
            self::assertSame(1, $writer->deleteComment($first));
        }
        self::assertSame(['delete'], array_column($this->sql, 0));
        self::assertSame(2, $this->logger->regionSummary('posts.comments.graph-fields')['evictions']);
        self::assertSame([[], [20], [30]], self::lists($this->session()));
    }

    public static function lookups(): iterable
    {
        foreach (['direct', 'graph'] as $mode) {
            yield "{$mode} canonical string" => [$mode === 'graph', '10', true];
            yield "{$mode} leading zero" => [$mode === 'graph', '010', false];
            yield "{$mode} overflow" => [$mode === 'graph', PHP_INT_MAX . '1', false];
        }
    }

    /** @dataProvider lookups */
    public function testDetachedLookupChecksTheSameIdentityAsCollectionReads(bool $graph, string $id, bool $valid): void
    {
        self::assertSame([[10], [20], [30]], self::lists($this->session()));
        $comment = new Comment();
        $comment->id = $id;
        $this->sql = [];
        try {
            self::move($this->session(), $graph, $comment, 2);
            self::assertTrue($valid);
        } catch (\UnexpectedValueException $error) {
            self::assertFalse($valid);
            self::assertStringContainsString('findCommentById', $error->getMessage());
            self::assertSame([], $this->sql);
            self::assertSame(0, $this->logger->summary()['evictions']);
            return;
        }

        self::assertSame($graph ? ['select', 'update', 'select'] : ['select', 'update'], array_column($this->sql, 0));
        self::assertSame(['id' => 10], $this->sql[0][2]);
        self::assertSame('10', $comment->id);
        self::assertSame($graph, $this->observer->containsEntity(Comment::class, 10));
        self::assertSame([[], [10, 20], [30]], self::lists($this->session()));
    }

    private function assertState(
        object $writer,
        Comment $first,
        int $owner,
        ?string $stamp,
        bool $committed = false,
        bool $graph = false,
    ): void {
        $context = $writer->sessionContext();
        self::assertSame($first, $context->identityMap->get(Comment::class, '10'));
        self::assertSame(['postId' => $owner, 'body' => 'first'], $context->snapshotMap->get(Comment::class, '10'));
        self::assertSame(!$committed || $graph, $this->observer->containsEntity(Comment::class, 10));
        self::assertTrue($this->observer->containsEntity(Comment::class, 20));
        foreach ([1, 2, 3] as $id) {
            self::assertSame(!$committed || $id === 3, $this->observer->containsCollection(Post::class . '::comments', ['postId' => $id]));
        }
        $revision = $this->cache->getQueryRevisions()->current('comments.owners');
        if ($committed) {
            self::assertNotNull($revision);
            self::assertNotSame($stamp, $revision);
        } else {
            self::assertSame($stamp, $revision);
            $before = $this->observerReads;
            self::assertSame([1, 2, 3], array_column($this->observer->owners(), 'post_id'));
            self::assertSame($before + (int)($stamp === null), $this->observerReads);
        }
        self::assertSame($committed ? 2 : 0, $this->logger->regionSummary('posts.comments.graph-fields')['evictions']);
    }

    private static function move(object $writer, bool $graph, Comment $comment, int $owner): void
    {
        $comment->postId = $owner;
        if ($graph) {
            $writer->updateGraph($comment, ['postId' => true]);
        } else {
            self::assertSame(1, $writer->updateComment($comment, ['postId' => true]));
        }
    }

    private static function lists(object $mapper): array
    {
        return array_map(static fn(Post $post): array => array_column($post->comments, 'id'), $mapper->findPostsByUser(7));
    }
}

interface CollectionSyncRepository extends PostCollectionGraphFieldsCacheRepository
{
    public function owners(): array;
    public function deleteComment(Comment $comment): int;
}
