<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Post\Upsert\Comment;
use Archetype\Codegen\Post\Upsert\Repository;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\IdentityKey;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\SqliteCacheFixture;
use Test\Support\CollectionUpsert;
use Test\Support\RecordingTransactionExecutor;

interface ReturningComment extends Repository
{
    public function save(Comment $comment): ?Comment;
}

/**
 * @group security
 * @requires extension pdo_sqlite
 */
final class CodegenCollectionUpsertTest extends TestCase
{
    use SqliteCacheFixture;

    protected function setUp(): void
    {
        $this->setUpCache();
        CollectionUpsert::seed($this->clients);
    }

    private function reader(string $registry): object
    {
        return $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
    }

    private function warm(string $registry): object
    {
        $reader = $this->reader($registry);
        self::assertSame([[10], [20], []], CollectionUpsert::ids($reader));
        self::assertSame([[10], []], CollectionUpsert::ids($reader, 8));
        foreach ([1, 2] as $id) {
            self::assertTrue($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => $id]));
        }
        return $reader;
    }

    public static function writes(): iterable
    {
        yield 'direct commit' => [false, true];
        yield 'graph commit' => [true, true];
        yield 'direct rollback' => [false, false];
        yield 'graph rollback' => [true, false];
    }

    public static function partialWrites(): iterable
    {
        yield 'direct, keep' => [false, false];
        yield 'graph, keep' => [true, false];
        yield 'direct, change body' => [false, true];
        yield 'graph, change body' => [true, true];
    }

    /** @dataProvider partialWrites */
    public function testProposedOwnerIsNotAConfirmedSnapshot(bool $graph, bool $changeBody): void
    {
        $registry = CollectionUpsert::registry($changeBody ? 'Edit' : 'Keep', [
            'upsertUpdate="post_id,body"' => $changeBody ? 'upsertUpdate="body"' : '',
        ]);
        $this->warm($registry);
        $context = new SessionContext();
        $writer = $registry::create($this->clients, $context, $this->cache, $this->logger);
        $work = new UnitOfWork(new MapperRegistry([Comment::class => $writer], $context), $this->db->getTransactionManager());
        $comment = clone $writer->byId(7, 10);
        $other = $writer->byId(7, 20);
        $comment->postId = 2;
        $comment->body = 'edit';
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        if ($graph) {
            $writer->insertGraph($comment);
        } else {
            self::assertSame($changeBody, $writer->put($comment));
        }
        $work->flush();
        self::assertSame(['insert'], $calls);
        $this->db->setLogger(null);
        $stored = $writer->byId(7, 10);
        self::assertSame(1, $stored->postId);
        self::assertSame($changeBody ? 'edit' : 'first', $stored->body);
        self::assertSame(['postId' => 1, 'body' => $stored->body], $context->snapshotMap->get(Comment::class, IdentityKey::encode([10, 7])));
        self::assertSame($other, $writer->byId(7, 20));
        self::assertSame([[10], [20], []], CollectionUpsert::ids($this->reader($registry)));
        if (!$changeBody) {
            self::assertSame(0, $this->logger->summary()['evictions']);
            self::assertSame(0, $this->logger->summary()['regionEvictions']);
        }
    }

    public function testAnotherUniqueIndexSelectsADifferentIdThanTheObject(): void
    {
        CollectionUpsert::checkAlternateKey($this->clients, $this->cache, $this->cache);
    }

    public function testRollbackDiscardsAnUnknownKeyFirstLoadedAfterTheConflict(): void
    {
        $registry = CollectionUpsert::registry('OtherKey', [
            'upsertConflict="org_id,id"' => 'upsertConflict="org_id,body"',
            'upsertUpdate="post_id,body"' => 'upsertUpdate="post_id"',
        ]);
        $this->warm($registry);
        $context = new SessionContext();
        $writer = $registry::create($this->clients, $context, $this->cache, $this->logger);
        $before = $writer->byId(7, 20);
        $comment = $this->reader($registry)->byId(7, 10);
        $comment->id = 99;
        $comment->postId = 2;
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $this->writeOnce($writer, $comment);
        self::assertSame(2, $writer->byId(7, 10)->postId);
        self::assertTrue($tx->rollBack());
        self::assertTrue($tx->commit());
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertSame($before, $context->identityMap->get(Comment::class, IdentityKey::encode([20, 7])));
        $key = IdentityKey::encode([10, 7]);
        self::assertNull($context->identityMap->get(Comment::class, $key));
        self::assertNull($context->snapshotMap->get(Comment::class, $key));
        self::assertSame(1, $writer->byId(7, 10)->postId);
    }

    public function testInvalidationUsesTheValuesBoundBeforeAnObserverChangesTheInput(): void
    {
        $registry = CollectionUpsert::registry('Keep', ['upsertUpdate="post_id,body"' => '']);
        $reader = $this->warm($registry);
        $writer = $this->reader($registry);
        $comment = clone $writer->byId(7, 10);
        $comment->id = 30;
        $comment->body = 'third';
        $this->db->setLogger(static function () use ($comment): void {
            $comment->postId = 2;
        });
        self::assertTrue($writer->put($comment));
        $this->db->setLogger(null);
        self::assertSame(2, $comment->postId);
        self::assertFalse($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 1]));
        self::assertTrue($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 2]));
        self::assertSame([[10, 30], [20], []], CollectionUpsert::ids($this->reader($registry)));
    }

    public function testPersistAllCannotRecreateAnUnconfirmedGraphSnapshot(): void
    {
        $registry = CollectionUpsert::registry('Edit', ['upsertUpdate="post_id,body"' => 'upsertUpdate="body"']);
        $context = new SessionContext();
        $writer = $registry::create($this->clients, $context, $this->cache, $this->logger);
        $work = new UnitOfWork(new MapperRegistry([Comment::class => $writer], $context), $this->db->getTransactionManager());
        $comment = $writer->byId(7, 10);
        $comment->postId = 2;
        $comment->body = 'edited';
        $work->persistAll([$comment], static fn(array $items) => $writer->insertGraph($items[0]), bulkThreshold: 1);
        $key = IdentityKey::encode([10, 7]);
        self::assertNull($context->identityMap->get(Comment::class, $key));
        self::assertNull($context->snapshotMap->get(Comment::class, $key));
        $work->flush();
        self::assertSame(1, $writer->byId(7, 10)->postId);
        self::assertSame('edited', $writer->byId(7, 10)->body);
    }

    private function writeOnce(object $writer, Comment $comment, bool $expected = true): void
    {
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        self::assertSame($expected, $writer->put($comment));
        $this->db->setLogger(null);
        self::assertSame(['insert'], $calls);
    }

    public function testFirstInsertWithKeepEvictsOnlyTheBoundOwner(): void
    {
        $registry = CollectionUpsert::registry('Keep', ['upsertUpdate="post_id,body"' => '']);
        $reader = $this->warm($registry);
        $writer = $this->reader($registry);
        $comment = clone $writer->byId(7, 10);
        $comment->id = 30;
        $comment->body = 'new';
        $this->writeOnce($writer, $comment);
        self::assertFalse($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 1]));
        self::assertTrue($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 2]));
        self::assertTrue($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 8, 'postId' => 1]));
        self::assertSame([[10, 30], [20], []], CollectionUpsert::ids($this->reader($registry)));
        $comment->postId = 2;
        $this->writeOnce($writer, $comment, false);
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertSame([[10, 30], [20], []], CollectionUpsert::ids($this->reader($registry)));
    }

    public function testStableKeyComesFromTheActualConflictTarget(): void
    {
        $this->db->update('CREATE UNIQUE INDEX one_comment ON comments (org_id, post_id)');
        $registry = CollectionUpsert::registry('OnePerPost', [
            'upsertConflict="org_id,id" upsertUpdate="post_id,body"' => 'upsertConflict="POST_ID,org_id" upsertUpdate="body"',
        ]);
        $reader = $this->warm($registry);
        $writer = $this->reader($registry);
        $comment = clone $writer->byId(7, 10);
        $comment->id = 99;
        $comment->body = 'revised';
        $this->writeOnce($writer, $comment);
        self::assertFalse($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 1]));
        self::assertTrue($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 2]));
        self::assertSame('revised', $writer->byId(7, 10)->body);
        self::assertNull($writer->byId(7, 99));
    }

    public static function ownerAliases(): iterable
    {
        yield 'move existing' => [false];
        yield 'insert first' => [true];
    }

    /** @dataProvider ownerAliases */
    public function testOwnerIdAliasCannotIdentifyTheMemberColumnInTheLoader(bool $keep): void
    {
        $registry = CollectionUpsert::registry($keep ? 'ParentKeep' : 'ParentId', [
            '<id property="id" column="post_id"/>' => '<id property="id" column="id"/>',
            'postId=post_id}' => 'postId=id}',
            'id AS post_id FROM posts' => 'id FROM posts',
        ] + ($keep ? ['upsertUpdate="post_id,body"' => ''] : []));
        $reader = $this->warm($registry);
        $writer = $this->reader($registry);
        $comment = clone $writer->byId(7, 10);
        if ($keep) {
            $comment->id = 30;
            $comment->body = 'new';
        }
        $comment->postId = 2;
        $this->writeOnce($writer, $comment);
        self::assertSame($keep, $reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 1]));
        self::assertFalse($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 2]));
        self::assertSame($keep ? [[10], [20, 30], []] : [[], [10, 20], []], CollectionUpsert::ids($this->reader($registry)));
        self::assertSame($keep ? 0 : 1, $this->logger->summary()['regionEvictions']);
    }

    public function testUnknownMissingAndNullPreviousOwnerDoNotRequireAnExtraRead(): void
    {
        $registry = CollectionUpsert::registry('Move');
        $this->warm($registry);
        $comment = new Comment();
        $comment->orgId = 7;
        $comment->id = 30;
        $comment->postId = null;
        $comment->body = 'third';
        $writer = $this->reader($registry);
        $this->writeOnce($writer, $comment);
        self::assertSame([[10], [20], []], CollectionUpsert::ids($this->reader($registry)));
        $comment = $writer->byId(7, 30);
        self::assertNull($comment->postId);
        $comment->postId = 3;
        $this->writeOnce($writer, $comment);
        self::assertSame([[10], [20], [30]], CollectionUpsert::ids($this->reader($registry)));
        $comment->postId = null;
        $this->writeOnce($this->reader($registry), $comment);
        self::assertSame([[10], [20], []], CollectionUpsert::ids($this->reader($registry)));
        self::assertNull($writer->byId(7, 30)->postId);
    }

    public function testNoL2OrNoFactoryAddsNoReads(): void
    {
        foreach ([CollectionUpsert::registry('Move'), CollectionUpsert::registry('NoCache', [
            'cacheUsage="read_write" cacheRegion="upsert.comments"' => '', 'lookup="cache"' => '',
        ])] as $registry) {
            $writer = $registry::create($this->clients, new SessionContext());
            $comment = $writer->byId(7, 10);
            $comment->postId = 3 - $comment->postId;
            $this->writeOnce($writer, $comment);
            $stored = $writer->byId(7, 10);
            self::assertNotSame($comment, $stored);
            self::assertSame($comment->postId, $stored->postId);
        }
    }

    public function testReturningPopulatesTheGraphFromTheRowWithoutSchedulingTwoEvictions(): void
    {
        $registry = CollectionUpsert::registry('Returned', [
            Repository::class => ReturningComment::class,
            'insert="put"' => 'insert="save"',
            '</mapper>' => <<<'XML'
                <insert id="save" returning="*" resultMap="CommentMap" assignToParam="comment"
                        upsert="pg" upsertConflict="org_id,id" upsertUpdate="body">
                  INSERT INTO comments (org_id, id, post_id, body)
                  VALUES (#{comment.orgId}, #{comment.id}, #{comment.postId}, #{comment.body})
                </insert>
              </mapper>
              XML,
        ]);
        $this->warm($registry);
        $writer = $this->reader($registry);
        $comment = clone $writer->byId(7, 10);
        $comment->body = 'new text';
        $comment->postId = 2;
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        $writer->insertGraph($comment);
        self::assertSame(['insert'], $calls);
        self::assertSame(1, $comment->postId);
        self::assertSame('new text', $comment->body);
        self::assertSame(1, $this->logger->summary()['regionEvictions']);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertSame([[10], [20], []], CollectionUpsert::ids($this->reader($registry)));
    }

    public function testAnUnrelatedConstraintErrorDoesNotPublishOrDetach(): void
    {
        $registry = CollectionUpsert::registry('Move');
        $reader = $this->warm($registry);
        $context = new SessionContext();
        $writer = $registry::create($this->clients, $context, $this->cache, $this->logger);
        $key = IdentityKey::encode([10, 7]);
        $old = $writer->byId(7, 10);
        $snapshot = $context->snapshotMap->get(Comment::class, $key);
        $copy = clone $old;
        $copy->body = 'second';
        $copy->postId = 2;
        try {
            $writer->put($copy);
            self::fail('Expected a duplicate body');
        } catch (\PDOException $error) {
            self::assertStringContainsString('UNIQUE', $error->getMessage());
        }
        self::assertSame($old, $context->identityMap->get(Comment::class, $key));
        self::assertSame($snapshot, $context->snapshotMap->get(Comment::class, $key));
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertTrue($reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => 1]));
    }

    public function testAnActiveTransactionMustSupportRollbackBeforeTheUpsertRuns(): void
    {
        $registry = CollectionUpsert::registry('Move');
        $comment = $this->reader($registry)->byId(7, 10);
        $comment->postId = 2;
        $client = $this->createMock(Client::class);
        $client->method('getTransactionManager')->willReturn(new RecordingTransactionExecutor(1));
        $client->expects(self::never())->method('insert');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $writer = $registry::create($clients, new SessionContext(), $this->cache);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('transaction hooks');
        $writer->insertGraph($comment);
    }

    /** @dataProvider writes */
    public function testTransfer(bool $graph, bool $commit): void
    {
        $registry = CollectionUpsert::registry('Move');
        $reader = $this->warm($registry);
        $context = new SessionContext();
        $writer = $registry::create($this->clients, $context, $this->cache, $this->logger);
        $tx = $this->db->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([Comment::class => $writer], $context), $tx);
        $key = IdentityKey::encode([10, 7]);
        $old = $writer->byId(7, 10);
        self::assertSame(1, $context->snapshotMap->get(Comment::class, $key)['postId']);
        $comment = clone $old;
        $comment->postId = 2;
        $comment->body = 'moved';
        $calls = [];
        $this->db->setLogger(static function (string $kind) use (&$calls): void {
            $calls[] = $kind;
        });
        $tx->beginTransaction();
        if ($graph) {
            $work->add($comment);
            $work->flush(FlushOptions::joinExisting());
        } else {
            self::assertTrue($writer->put($comment));
        }
        self::assertSame(['insert'], $calls);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertTrue($commit ? $tx->commit() : $tx->rollBack());
        $work->flush();
        $work->flush();
        self::assertSame(['insert'], $calls);
        $this->db->setLogger(null);
        self::assertSame($commit ? 2 : 1, $this->db->select('SELECT post_id FROM comments WHERE org_id=7 AND id=10')[0]['post_id']);
        foreach ([1, 2] as $postId) {
            self::assertSame(!$commit, $reader->containsCollection(CollectionUpsert::RELATION, ['orgId' => 7, 'postId' => $postId]));
        }
        self::assertSame($commit ? [[], [10, 20], []] : [[10], [20], []], CollectionUpsert::ids($this->reader($registry)));
        self::assertSame([[10], []], CollectionUpsert::ids($this->reader($registry), 8));
        self::assertSame($commit ? 1 : 0, $this->logger->summary()['regionEvictions']);
        self::assertSame($commit ? null : $old, $context->identityMap->get(Comment::class, $key));
        if ($commit) {
            self::assertNull($context->snapshotMap->get(Comment::class, $key));
        }
        $managed = $writer->byId(7, 10);
        self::assertSame($managed, $context->identityMap->get(Comment::class, $key));
        self::assertSame($commit ? 2 : 1, $managed->postId);
        self::assertSame($commit ? 'moved' : 'first', $managed->body);
        self::assertSame($managed->postId, $context->snapshotMap->get(Comment::class, $key)['postId']);
    }
}
