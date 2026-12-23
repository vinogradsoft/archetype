<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Post\ExampleDynamicLookupCache\Comment;
use Archetype\Codegen\Post\ExampleDynamicLookupCache\Post;
use Archetype\Codegen\Post\ExampleDynamicLookupCache\PostCollectionDynamicLookupCacheRepository;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\SqliteCacheFixture;
use Test\Support\GeneratedClasses;
use Test\Support\Interfaces\StaticCommentMove;

final class LocalizedComment
{
    public int $id;
    public string $culture;
    public int $postId;
    public string $body;
}

interface LocalizedComments
{
    public function findPostsByUser(int $userId): array;
    public function findCommentsByPost(int $postId): array;
    public function findCommentById(int &$wanted, string $language): ?LocalizedComment;
    public function updateComment(LocalizedComment $comment, array $fields): int;
    public function deleteComment(LocalizedComment $comment): int;
}

interface CompetingCommentReads extends PostCollectionDynamicLookupCacheRepository
{
    public function listForPost(int $id): array;
}

interface RenamedCommentRead extends CompetingCommentReads
{
    public function findCommentById(int $wanted): ?Comment;
}

final class LookupKeyComment
{
    public ?\Closure $onId = null;
    public ?\Closure $onPrevious = null;
    public int|string $id {
        get => $this->onId === null ? $this->id : ($this->onId)($this->id);
    }
    public int $oldPostId = 1 {
        get => $this->onPrevious === null ? $this->oldPostId : ($this->onPrevious)($this->oldPostId);
    }
    public int $postId;
    public string $body;
}

interface LookupKeyComments
{
    public function findPostsByUser(int $userId): array;
    public function findCommentsByPost(int $postId): array;
    public function findCommentById(int $id): ?LookupKeyComment;
    public function updateComment(LookupKeyComment $comment, array $fields): int;
    public function deleteComment(LookupKeyComment $comment): int;
}

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheLookupTest extends TestCase
{
    use SqliteCacheFixture;

    private const string FIXTURE = __DIR__ . '/../fixtures/xml/codegen/codegen-post-select-collection-cache-dynamic-lookup.xml';
    private const string LIST = <<<'XML'
        <select id="listForPost" resultMap="CommentMap">
          SELECT id, post_id, body FROM comments WHERE post_id = #{id} ORDER BY id
        </select>
        XML;

    private array $queries = [];

    protected function setUp(): void
    {
        $this->setUpCache();
        $this->db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $this->db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $this->db->insert("INSERT INTO posts VALUES (1, 7, 'A'), (10, 7, 'B'), (20, 7, 'C')");
        $this->db->insert("INSERT INTO comments VALUES (10, 1, 'X'), (11, 10, 'Y'), (12, 20, 'Z')");
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->queries[] = [$kind, preg_replace('/\s+/', ' ', trim($sql)), $params];
        });
    }

    private function generate(string $xml, string $variant, ?string $interface = null): string
    {
        $xml = str_replace('<mapper ', '<mapper classPrefix="Lookup' . $variant . '" ', $xml);
        $mapping = (new MappingCompiler())->compileXml($xml, $interface);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return $mapping->symbols->registry;
    }

    private function session(string $registry): object
    {
        return $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
    }

    private function lists(string $registry): array
    {
        return array_map(static fn(Post $post) => array_column($post->comments, 'id'), $this->session($registry)->findPostsByUser(7));
    }

    private function move(): Comment
    {
        $comment = new Comment();
        $comment->id = 10;
        $comment->postId = 10;
        $comment->body = 'X';
        return $comment;
    }

    public static function orders(): iterable
    {
        yield 'no competing statement' => ['Single', null, 'id'];
        foreach (['Before', 'After'] as $order) {
            foreach (['id', 'wanted'] as $name) {
                yield "$order $name" => [$order . ucfirst($name), $order, $name];
            }
        }
    }

    /** @dataProvider orders */
    public function testOnlyTheDeclaredKeySelectCanRecoverTheOwner(string $variant, ?string $order, string $name): void
    {
        $xml = str_replace(
            'WHERE id = #{id}',
            'WHERE id = #{' . $name . '}',
            file_get_contents(self::FIXTURE),
        );
        $interface = null;
        if ($order !== null) {
            $at = $order === 'Before' ? '<select id="findCommentById"' : '<update id="updateComment"';
            $xml = str_replace($at, self::LIST . $at, $xml);
            $interface = $name === 'wanted' ? RenamedCommentRead::class : CompetingCommentReads::class;
        }
        $registry = $this->generate($xml, $variant, $interface);
        self::assertSame([[10], [11], [12]], $this->lists($registry));
        self::assertCount(4, $this->queries);
        $writer = $this->session($registry);
        $this->queries = [];
        self::assertSame(1, $writer->updateComment($this->move(), ['postId' => true]));
        $write = $this->queries;

        $this->queries = [];
        $after = $this->lists($registry);
        self::assertSame([[], [10, 11], [12]], $after);
        self::assertCount(4, $this->queries);
        self::assertSame([10, 11], array_column($this->db->select('SELECT id FROM comments WHERE post_id = 10 ORDER BY id'), 'id'));
        self::assertSame([], $this->db->select('SELECT id FROM comments WHERE post_id = 1'));
        self::assertSame(['select', 'update'], array_column($write, 0));
        self::assertSame("SELECT id, post_id, body FROM comments WHERE id = :{$name}", $write[0][1]);
        self::assertSame([$name => 10], $write[0][2]);
        self::assertSame([['postId' => 1], ['postId' => 10], [$name => 12]], array_slice(array_column($this->queries, 2), 1, 3));
        self::assertSame(2, $this->logger->summary()['evictions']);
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
    }

    public function testCompositeIdentityUsesTheMethodOrderForBothReadsAndWrites(): void
    {
        $this->db->update("ALTER TABLE comments ADD COLUMN locale TEXT NOT NULL DEFAULT 'en'");
        $xml = str_replace(
            [
                Comment::class . '"', '<id property="id" column="id"/>',
                '<result property="body"', 'SELECT id, body', 'SELECT id, post_id, body',
                'WHERE id = #{id}', 'WHERE id = #{comment.id}',
            ],
            [
                LocalizedComment::class . '"', '<id property="culture" column="locale"/><id property="id" column="id"/>',
                '<result property="postId" column="post_id"/><result property="body"',
                'SELECT id, locale, post_id, body', 'SELECT id, locale, post_id, body',
                'WHERE locale = #{language} AND id = #{wanted}', 'WHERE id = #{comment.id} AND locale = #{comment.culture}',
            ],
            file_get_contents(self::FIXTURE),
        );
        $registry = $this->generate($xml, 'Composite', LocalizedComments::class);
        self::assertSame([[10], [11], [12]], $this->lists($registry));
        $this->queries = [];
        self::assertSame([[10], [11], [12]], $this->lists($registry));
        self::assertCount(4, $this->queries);
        self::assertSame([10, 11, 12], array_column(array_column($this->queries, 2), 'wanted'));
        $comment = new LocalizedComment();
        $comment->id = 10;
        $comment->culture = 'en';
        $comment->postId = 10;
        $comment->body = 'X';
        $this->queries = [];
        self::assertSame(1, $this->session($registry)->updateComment($comment, ['postId' => true]));
        self::assertSame(['select', 'update'], array_column($this->queries, 0));
        self::assertSame(['language' => 'en', 'wanted' => 10], $this->queries[0][2]);
        self::assertSame([[], [10, 11], [12]], $this->lists($registry));
    }

    public static function writes(): iterable
    {
        yield 'direct' => ['updateComment'];
        yield 'graph' => ['updateGraph'];
    }

    /** @dataProvider writes */
    public function testLookupOnlyOwnerUsesTheSameRawIdForTheWrite(string $method): void
    {
        $xml = str_replace(
            [Comment::class . '"', 'cacheUsage="read_only"'],
            [LookupKeyComment::class . '"', 'cacheUsage="read_write"'],
            file_get_contents(self::FIXTURE),
        );
        $registry = $this->generate($xml, 'HookedId', LookupKeyComments::class);
        self::assertSame([[10], [11], [12]], $this->lists($registry));
        $comment = new LookupKeyComment();
        $comment->id = '10';
        $comment->postId = 10;
        $comment->body = 'X';
        $reads = 0;
        $comment->onId = static function (string $id) use (&$reads): int|string {
            return ++$reads === 1 ? $id : 12;
        };
        $this->queries = [];
        $failure = null;
        try {
            $this->session($registry)->$method($comment, ['postId' => true]);
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        self::assertSame(['select'], array_column($this->queries, 0));
        self::assertNotNull($failure);
        self::assertStringContainsString('changed', $failure->getMessage());
        self::assertSame(['id' => 10], $this->queries[0][2]);
        self::assertSame([[10], [11], [12]], $this->lists($registry));

        // The lookup method accepts int, while the entity and SQL can use a numeric string.
        $comment->onId = null;
        $this->queries = [];
        $this->session($registry)->$method($comment, ['postId' => true]);
        self::assertSame(['select', 'update'], array_column($this->queries, 0));
        self::assertSame('10', $this->queries[1][2]['comment__id']);
        self::assertSame([[], [10, 11], [12]], $this->lists($registry));
    }

    /** @dataProvider writes */
    public function testPreviousOwnerInWhereIsCheckedOnlyWhenUsedForEviction(string $method): void
    {
        $xml = str_replace(
            [
                Comment::class . '"', 'cacheUsage="read_only"', '<result property="body"', 'SELECT id, body',
                '<field property="body"', 'WHERE id = #{comment.id}',
            ],
            [
                LookupKeyComment::class . '"', 'cacheUsage="read_write"',
                '<result property="postId" column="post_id"/><result property="body"', 'SELECT id, post_id, body',
                '<field property="oldPostId" column="old_post_id" write="never"/><field property="body"',
                'WHERE id = #{comment.id} AND post_id = #{comment.oldPostId}',
            ],
            file_get_contents(self::FIXTURE),
        );
        $registry = $this->generate($xml, 'HookedWhere', LookupKeyComments::class);
        self::assertSame([[10], [11], [12]], $this->lists($registry));
        $comment = new LookupKeyComment();
        $comment->id = 10;
        $comment->postId = 10;
        $comment->body = 'X';
        $reads = 0;
        $comment->onPrevious = static function (int $id) use (&$reads): int {
            return ++$reads === 1 ? 20 : $id;
        };
        $this->queries = [];
        $failure = null;
        try {
            $this->session($registry)->$method($comment, ['postId' => true]);
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        self::assertSame([], $this->queries);
        self::assertNotNull($failure);
        self::assertStringContainsString('changed', $failure->getMessage());
        self::assertSame([[10], [11], [12]], $this->lists($registry));

        $writer = $this->session($registry);
        $loaded = $writer->findCommentById(10);
        $loaded->postId = 10;
        $loaded->onPrevious = static function (int $id) use (&$reads): int {
            ++$reads;
            return $id;
        };
        $reads = 0;
        $this->queries = [];
        $writer->$method($loaded, ['postId' => true]);
        self::assertSame(['update'], array_column($this->queries, 0));
        self::assertSame(1, $reads, 'A complete snapshot avoids reading the WHERE property for eviction.');
        self::assertSame([[], [10, 11], [12]], $this->lists($registry));
    }

    /** @dataProvider writes */
    public function testProjectionWithoutOwnerOnlyAllowsTextChanges(string $method): void
    {
        $xml = str_replace(
            ['lookup="cache"', 'SELECT id, post_id, body'],
            ['lookup="primaryKey"', 'SELECT id, body'],
            file_get_contents(self::FIXTURE),
        );
        $registry = $this->generate($xml, 'Partial');
        self::assertSame([[10], [11], [12]], $this->lists($registry));
        $writer = $this->session($registry);
        $comment = $this->move();
        $comment->body = 'edit';
        $writer->$method($comment, ['body' => true]);
        $this->queries = [];
        try {
            $writer->$method($comment, ['postId' => true]);
            self::fail('Missing post_id must not be treated as SQL NULL.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('::comments', $error->getMessage());
            self::assertStringContainsString('post_id', $error->getMessage());
        }
        self::assertSame([], $this->queries);
        self::assertSame([['post_id' => 1, 'body' => 'edit']], $this->db->select('SELECT post_id, body FROM comments WHERE id = 10'));
        self::assertSame([[10], [11], [12]], $this->lists($registry));
    }

    /** @dataProvider writes */
    public function testNullInACompleteSnapshotDoesNotTriggerLookup(string $method): void
    {
        $xml = str_replace(
            ['<result property="body"', 'SELECT id, body'],
            ['<result property="postId" column="post_id"/><result property="body"', 'SELECT id, post_id, body'],
            file_get_contents(self::FIXTURE),
        );
        $registry = $this->generate($xml, 'Snapshot');
        $this->db->update('UPDATE comments SET post_id = NULL WHERE id = 10');
        $writer = $this->session($registry);
        $comment = $writer->findCommentById(10);
        self::assertNull($comment->postId);
        $comment->postId = 10;
        $this->queries = [];
        $writer->$method($comment, ['postId' => true]);
        self::assertSame(['update'], array_column($this->queries, 0));
        self::assertSame(10, $this->db->select('SELECT post_id FROM comments WHERE id = 10')[0]['post_id']);
    }

    /** @dataProvider writes */
    public function testSqlNullFromADetachedLookupIsAConfirmedAbsenceOfOwner(string $method): void
    {
        $this->db->update('UPDATE comments SET post_id = NULL WHERE id = 10');
        $registry = $this->generate(file_get_contents(self::FIXTURE), 'DetachedNull');
        self::assertSame([[], [11], [12]], $this->lists($registry));
        $writer = $this->session($registry);
        $this->queries = [];
        $writer->$method($this->move(), ['postId' => true]);
        self::assertSame(['select', 'update'], array_column($this->queries, 0));
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertSame([[], [10, 11], [12]], $this->lists($registry));
    }

    public function testTechnicalReadAlwaysExecutesItsOwnSqlEvenForAManagedEntity(): void
    {
        $registry = $this->generate(file_get_contents(self::FIXTURE), 'Technical');
        $reader = $this->session($registry);
        $this->queries = [];
        $first = $reader->findCommentById(10);
        self::assertSame($first, $reader->findCommentById(10));
        self::assertSame(['select', 'select'], array_column($this->queries, 0));
    }

    public static function unusableSources(): iterable
    {
        yield 'no declaration' => [' lookup="cache"', ''];
        yield 'different client' => ['lookup="cache"', 'lookup="cache" client="replica"'];
        yield 'wrong table' => ['FROM comments' . "\n    WHERE id", 'FROM archived_comments WHERE id'];
        yield 'owner missing' => ['SELECT id, post_id, body', 'SELECT id, body'];
        yield 'unrelated alias' => ['SELECT id, post_id, body', 'SELECT id, id AS post_id, body'];
    }

    /** @dataProvider unusableSources */
    public function testStaticMoveNeedsACompleteLookupOfTheSameData(string $from, string $to): void
    {
        $xml = str_replace($from, $to, file_get_contents(self::FIXTURE));
        $xml = preg_replace('~<set>.*?</set>~s', 'SET post_id = #{comment.postId}', $xml);
        try {
            (new MappingCompiler())->compileXml($xml, StaticCommentMove::class);
            self::fail('Unsafe move was accepted');
        } catch (MappingException $error) {
            self::assertSame('updateComment', $error->statementId);
            self::assertStringContainsString('::comments', $error->description);
            self::assertStringContainsString('post_id', $error->description);
        }
    }

    public static function inconsistentWrites(): iterable
    {
        yield 'different row' => ['id = #{comment.id}', 'id = #{comment.body}', 'WHERE', 'id'];
        yield 'more than one ID' => ['id = #{comment.id}', 'id = #{comment.id} OR id = #{comment.body}', 'WHERE', 'id'];
        yield 'expression on ID' => ['id = #{comment.id}', 'id = #{comment.id} + 1', 'WHERE', 'id'];
        yield 'other owner' => ['post_id = #{comment.postId}', 'post_id = #{comment.body}', 'SET', 'post_id'];
        yield 'computed owner' => ['post_id = #{comment.postId}', 'post_id = #{comment.postId} + 1', 'SET', 'post_id'];
    }

    /** @dataProvider inconsistentWrites */
    public function testCacheKeysMustMatchTheBindingsSentToSql(string $from, string $to, string $clause, string $column): void
    {
        [$update, $delete] = explode('<delete ', file_get_contents(self::FIXTURE));
        foreach ([false, true] as $static) {
            $sql = $static ? preg_replace('~<set>.*?</set>~s', 'SET post_id = #{comment.postId}', $update) : $update;
            $xml = str_replace($from, $to, $sql) . '<delete ' . $delete;
            try {
                (new MappingCompiler())->compileXml($xml, $static ? StaticCommentMove::class : null);
                self::fail('The lists would be invalidated for a different row or owner');
            } catch (MappingException $error) {
                self::assertSame('updateComment', $error->statementId);
                self::assertStringContainsString('::comments', $error->description);
                self::assertStringContainsString($clause, $error->description);
                self::assertStringContainsString("'{$column}'", $error->description);
            }
        }
    }

    public function testADeleteCannotUseTheSnapshotOfAnotherRow(): void
    {
        $xml = str_replace(
            ['<result property="body"', 'SELECT id, body', "DELETE FROM comments\n    WHERE id = #{comment.id}"],
            ['<result property="postId" column="post_id"/><result property="body"', 'SELECT id, post_id, body',
                'DELETE FROM comments WHERE id = #{comment.body}'],
            file_get_contents(self::FIXTURE),
        );
        $this->expectException(MappingException::class);
        $this->expectExceptionMessageMatches("/::comments.*WHERE.*'id'.*deleteComment/");
        (new MappingCompiler())->compileXml($xml);
    }

    public static function wrongLookups(): iterable
    {
        yield 'literal replacing a mapped field' => ['SELECT id, post_id, body', 'SELECT id, post_id, NULL AS body'];
        yield 'same named parameter on a list' => ['WHERE id = #{id}', 'WHERE post_id = #{id}'];
        yield 'fake ID expression' => ['SELECT id, post_id, body', 'SELECT #{id} AS id, post_id, body'];
        yield 'synthetic key' => ["SELECT id, post_id, body\n    FROM comments\n    WHERE id = #{id}", 'SELECT #{id} AS id'];
        yield 'owner passed off as ID' => ["SELECT id, post_id, body\n    FROM comments\n    WHERE id", 'SELECT post_id AS id, post_id, body FROM comments WHERE post_id'];
    }

    /** @dataProvider wrongLookups */
    public function testAnExplicitMarkerAloneDoesNotProveTheId(string $from, string $to): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("lookup on select 'findCommentById'");
        (new MappingCompiler())->compileXml(str_replace($from, $to, file_get_contents(self::FIXTURE)));
    }

    public function testNoImplicitReadOfAnUndeclaredMethodOrAnotherClient(): void
    {
        foreach (['' => 'None', 'lookup="cache" client="other"' => 'Elsewhere'] as $attr => $prefix) {
            $xml = str_replace('lookup="cache"', $attr, file_get_contents(self::FIXTURE));
            $compiled = (new MappingCompiler())->compileXml($xml);
            self::assertSame([], $compiled->cache->collectionReads->lookups);
            self::assertNull($compiled->dml('updateComment')->direct->targets[0]->lookup);
            self::assertNull($compiled->writes->operations['CommentMap']->update->evictions[0]->lookup);
            $writer = $this->session($this->generate($xml, $prefix));
            $this->queries = [];
            $failure = null;
            try {
                $writer->updateComment($this->move(), ['postId' => true]);
            } catch (\RuntimeException $e) {
                $failure = $e;
            }
            self::assertNotNull($failure);
            self::assertStringContainsString('post_id', $failure->getMessage());
            self::assertSame([], $this->queries);
        }
    }

    public function testOwnerLookupAndTargetLookupAreCheckedAgainstTheWriteClient(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-post-select-collection-cache-owner-dynamic-lookup.xml');
        $xml = str_replace('lookup="cache"', 'lookup="cache" client="primary"', $xml);
        $compiled = (new MappingCompiler())->compileXml($xml);
        self::assertNull($compiled->dml('updatePost')->direct->owners[0]->lookup);
        self::assertNull($compiled->writes->operations['PostMap']->update->evictions[0]->lookup);
        $same = (new MappingCompiler())->compileXml(str_replace('id="updatePost"', 'id="updatePost" client="primary"', $xml));
        $plan = $same->dml('updatePost')->direct->owners[0]->lookup;
        self::assertSame($same->statement('findPostById')->lookup, $plan->source);
        self::assertSame(['postSlug' => 'post_slug'], $plan->rowColumns);
        self::assertSame('slug', $plan->source->columns['post_slug']);
    }

    public static function invalidRows(): iterable
    {
        yield 'no row' => [[], 'no row'];
        yield 'missing field' => [[['id' => 10, 'body' => 'X']], 'post_id'];
        yield 'missing ID' => [[['post_id' => 1]], 'ID'];
        yield 'non scalar owner' => [[['id' => 10, 'post_id' => []]], 'post_id'];
        yield 'wrong ID' => [[['id' => 11, 'post_id' => 1]], 'ID'];
        yield 'numeric lookalike' => [[['id' => '010', 'post_id' => 1]], 'ID'];
        yield 'floating-point ID' => [[['id' => 10.0, 'post_id' => 1]], 'ID'];
        yield 'malformed row' => [[false], 'ID'];
        yield 'several rows' => [[['id' => 10, 'post_id' => 1], ['id' => 10, 'post_id' => 2]], 'multiple rows'];
    }

    /** @dataProvider invalidRows */
    public function testUnconfirmedRowStopsTheUpdate(array $rows, string $reason): void
    {
        $registry = $this->generate(file_get_contents(self::FIXTURE), 'Rows');
        $db = $this->createMock(Client::class);
        $db->method('getTransactionManager')->willReturn($this->db->getTransactionManager());
        $db->expects(self::once())->method('select')->willReturn($rows);
        $db->expects(self::never())->method('update');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $writer = $registry::create($clients, new SessionContext(), $this->cache);
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessageMatches('/findCommentById.*' . preg_quote($reason, '/') . '/');
        $writer->updateComment($this->move(), ['postId' => true]);
    }
}
