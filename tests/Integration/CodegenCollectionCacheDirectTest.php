<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\L2CacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Post\ExampleNestedCache\Comment;
use Archetype\Codegen\Post\ExampleNestedCache\ExampleNestedCacheRegistry;
use Archetype\Codegen\Post\ExampleTargetSelectCollectionCache\ExampleTargetSelectCollectionCacheRegistry;
use Archetype\Codegen\Post\ExampleWriteMapCache\Comment as WriteMapComment;
use Archetype\Codegen\Post\ExampleWriteMapCache\ExampleWriteMapCacheRegistry;
use Archetype\Codegen\Post\ExampleWriteMapCache\Post as WriteMapPost;
use Archetype\Codegen\Relations\ExampleDetachCache\ExampleDetachCacheRegistry;
use Archetype\Codegen\Relations\ExampleDetachCache\Project as DetachProject;
use Archetype\Codegen\Relations\ExampleDetachCache\User as DetachUser;
use Archetype\Codegen\Relations\ExampleLinkCache\ExampleLinkCacheRegistry;
use Archetype\Codegen\Relations\ExampleLinkCache\Project as LinkProject;
use Archetype\Codegen\Relations\ExampleLinkCache\User as LinkUser;
use Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerCache\ExampleOrphanRemovalByOwnerCacheRegistry;
use Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerCache\User as ProjectOwner;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\ExampleUpdateBatchCacheRegistry;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\Project as BatchProject;
use Archetype\Codegen\Relations\ExampleUpdateBatchCache\User as BatchOwner;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Mapper\SessionContext;
use PHPUnit\Framework\TestCase;
use Test\Integration\Support\SqliteCacheFixture;
use Test\Support\GeneratedClasses;

/** @requires extension pdo_sqlite */
final class CodegenCollectionCacheDirectTest extends TestCase
{
    use SqliteCacheFixture;

    /** @var list<array{string, array<array-key, mixed>|null}> */
    private array $queries = [];

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2) . '/tests/fixtures/xml/codegen';
        foreach ([
            'post-select-collection-cache',
            'post-select-collection-cache-target-select',
            'post-select-collection-cache-write-map',
            'relation-link-collection-cache',
            'relation-orphan-removal-by-owner-collection-cache',
            'relation-detach-collection-cache',
            'relation-update-batch-collection-cache',
        ] as $fixture) {
            $mapping = (new MappingCompiler())->compileFile("{$root}/codegen-{$fixture}.xml");
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
        }
    }

    protected function setUp(): void
    {
        $this->setUpCache();
    }

    private function recordQueries(): void
    {
        $this->db->setLogger(function (string $kind, string $sql, ?array $params): void {
            $this->queries[] = [$kind, $params];
        });
    }

    private function seedComments(): void
    {
        $this->db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $this->db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, body TEXT)');
        $this->db->insert("INSERT INTO posts VALUES (1, 7, 'First'), (2, 8, 'Other')");
        $this->db->insert("INSERT INTO comments VALUES (10, 1, 23, 'A'), (11, 1, 23, 'B'), (12, 2, 24, 'C')");
    }

    public function testDirectAndCachedReadsShareManagedComments(): void
    {
        $this->seedComments();
        $session = new SessionContext();
        $mapper = ExampleNestedCacheRegistry::create($this->clients, $session, $this->cache, $this->logger);
        $this->recordQueries();
        $comments = $mapper->findCommentsByPost(1);
        self::assertSame([['select', ['postId' => 1]]], $this->queries);
        self::assertSame([10, 11], array_column($comments, 'id'));
        self::assertSame(['A', 'B'], array_column($comments, 'body'));
        self::assertSame($comments[0], $session->identityMap->get(Comment::class, '10'));
        self::assertSame(['postId' => 1, 'body' => 'A'], $session->snapshotMap->get(Comment::class, '10'));

        $comments[0]->body = 'local';
        self::assertSame($comments, $mapper->findPostsByUser(7)[0]->comments);
        self::assertSame('local', $comments[0]->body);
        self::assertSame(1, $this->logger->regionSummary('posts.comments')['puts']);

        $this->queries = [];
        $fresh = ExampleNestedCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $loaded = $fresh->findPostsByUser(7)[0]->comments;
        self::assertSame([
            ['select', ['userId' => 7]],
            ['select', ['id' => 10]],
            ['select', ['id' => 11]],
        ], $this->queries);
        self::assertSame(1, $this->logger->regionSummary('posts.comments')['hits']);
        self::assertNotSame($comments[0], $loaded[0]);
        self::assertSame(['A', 'B'], array_column($loaded, 'body'));
    }

    public function testNestedSelectLoadsTheAuthorOncePerKeyOnDirectAndCachedReads(): void
    {
        $this->seedComments();
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $this->db->insert("INSERT INTO users VALUES (23, 'alice'), (24, 'bob')");
        $registry = ExampleTargetSelectCollectionCacheRegistry::class;
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache);
        $this->recordQueries();
        $direct = $mapper->findCommentsByPost(1);
        self::assertSame([['select', ['postId' => 1]], ['select', ['id' => 23]]], $this->queries);
        self::assertSame('alice', $direct[0]->author->username);
        self::assertSame($direct[0]->author, $direct[1]->author);
        self::assertSame($direct, $mapper->findPostsByUser(7)[0]->comments);

        $this->queries = [];
        $fresh = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $cached = $fresh->findPostsByUser(7)[0]->comments;
        self::assertSame([['select', ['userId' => 7]], ['select', ['id' => 23]]], $this->queries);
        self::assertSame(1, $this->logger->regionSummary('posts.comments')['hits']);
        self::assertSame([10, 11], array_column($cached, 'id'));
        self::assertSame('alice', $cached[0]->author->username);
        self::assertSame($cached[0]->author, $cached[1]->author);
        self::assertNotSame($direct[0]->author, $cached[0]->author);
    }

    private function seedWriteMapPosts(): void
    {
        $this->db->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $this->db->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $this->db->insert("INSERT INTO posts VALUES (1, 7, 'First'), (2, 7, 'Second')");
    }

    public function testInsertUsesTheWriteOnlyPostIdAndEvictsOnlyThatListAtCommit(): void
    {
        $this->seedWriteMapPosts();
        $registry = ExampleWriteMapCacheRegistry::class;
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $relation = WriteMapPost::class . '::comments';
        $mapper->findPostsByUser(7);
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 1]));
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 2]));

        $comment = new WriteMapComment();
        $comment->id = 31;
        $comment->postId = 2;
        $comment->body = 'new';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(31, $mapper->insertComment($comment));
        self::assertSame([['post_id' => 2, 'body' => 'new']], $this->db->select('SELECT post_id, body FROM comments'));
        self::assertSame(0, $this->logger->summary()['evictions']);
        $comment->postId = 1;
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 1]));
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 2]));

        $posts = $registry::create($this->clients, new SessionContext(), $this->cache)->findPostsByUser(7);
        self::assertSame([], $posts[0]->comments);
        self::assertSame([31], array_column($posts[1]->comments, 'id'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function commentWrites(): iterable
    {
        yield 'direct update' => ['updateComment', false];
        yield 'graph update' => ['updateCommentSelf', false];
        yield 'direct delete' => ['deleteComment', true];
        yield 'graph delete' => ['deleteCommentGraph', true];
    }

    /** @dataProvider commentWrites */
    public function testWriteMapSuppliesTheOwnerMissingFromTheSnapshot(string $method, bool $delete): void
    {
        $this->seedWriteMapPosts();
        $this->db->insert("INSERT INTO comments VALUES (31, 2, 'before')");
        $session = new SessionContext();
        $mapper = ExampleWriteMapCacheRegistry::create($this->clients, $session, $this->cache, $this->logger);
        $relation = WriteMapPost::class . '::comments';
        $comment = $mapper->findPostsByUser(7)[1]->comments[0];
        self::assertSame(['id' => 31, 'body' => 'before'], $session->snapshotMap->get($comment::class, '31'));
        self::assertSame(2, $this->logger->summary()['puts']);

        $comment->postId = 2;
        $comment->body = 'after';
        $mapper->{$method}($comment);
        self::assertSame(
            $delete ? [] : [['post_id' => 2, 'body' => 'after']],
            $this->db->select('SELECT post_id, body FROM comments')
        );
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertTrue($mapper->containsCollection($relation, ['postId' => 1]));
        // An entry without a target lookup can also return false on a hit. Require an actual miss.
        $misses = $this->logger->summary()['misses'];
        self::assertFalse($mapper->containsCollection($relation, ['postId' => 2]));
        self::assertSame($misses + 1, $this->logger->summary()['misses']);
    }

    /**
     * These mappings have no owner SELECT. Seed real keys on misses without copying their encoding.
     * @param class-string $registry
     */
    private function cacheProjectLists(string $registry, string $relation): void
    {
        $logger = $this->createStub(L2CacheLogger::class);
        $logger->method('miss')->willReturnCallback(function (string $region, string $key) use ($relation): void {
            $entry = ['ids' => [], 'meta' => ['relation' => $relation, 'key' => $key]];
            $this->cache->getCollectionRegion($region)->put($key, $entry, 0);
        });
        $reader = $registry::create($this->clients, new SessionContext(), $this->cache, $logger);
        foreach ([7, 8] as $owner) {
            self::assertFalse($reader->containsCollection($relation, ['userId' => $owner]));
            self::assertTrue($reader->containsCollection($relation, ['userId' => $owner]));
        }
    }

    public function testLinkUpsertCanMoveAProjectFromAnotherUser(): void
    {
        $xml = file_get_contents(__DIR__ . '/../fixtures/xml/codegen/codegen-relation-link-collection-cache.xml');
        $mapping = (new MappingCompiler())->compileXml(strtr($xml, [
            '<mapper ' => '<mapper classPrefix="MoveLink" ',
            'cacheUsage="read_only"' => 'cacheUsage="read_write"',
            '<insert id="linkUserProject">' => '<insert id="linkUserProject" returning="project_id"'
                . ' upsert="pg" upsertConflict="project_id" upsertUpdate="user_id">',
        ]));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $this->db->update('CREATE TABLE user_projects (user_id INTEGER, project_id INTEGER PRIMARY KEY)');
        $this->db->insert('INSERT INTO user_projects VALUES (8, 42)');
        $registry = $mapping->symbols->registry;
        $relation = LinkUser::class . '::projects';
        $this->cacheProjectLists($registry, $relation);
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $user = new LinkUser();
        $project = new LinkProject();
        MapperHelper::assignKey($user, 'id', 7);
        MapperHelper::assignKey($project, 'id', 42);
        MapperHelper::assignKey($user, 'projects', [$project]);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(42, $mapper->linkUserProject($user, $project));
        self::assertTrue($tx->rollBack());
        self::assertTrue($mapper->containsCollection($relation, ['userId' => 8]));
        $tx->beginTransaction();
        $this->recordQueries();
        $mapper->updateGraph($user);
        self::assertSame(['delete', 'insert'], array_column($this->queries, 0));
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertTrue($tx->commit());
        self::assertSame([['user_id' => 7, 'project_id' => 42]], $this->db->select('SELECT * FROM user_projects'));
        self::assertSame(1, $this->logger->summary()['regionEvictions']);
        foreach ([7, 8] as $id) {
            self::assertFalse($mapper->containsCollection($relation, ['userId' => $id]));
        }
    }

    public function testLinkAndUnlinkClearTheRegionForAnUnprovenJoin(): void
    {
        $this->db->update('CREATE TABLE user_projects (user_id INTEGER, project_id INTEGER)');
        $this->db->insert('INSERT INTO user_projects VALUES (8, 43)');
        $registry = ExampleLinkCacheRegistry::class;
        $relation = LinkUser::class . '::projects';
        $this->cacheProjectLists($registry, $relation);
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $user = new LinkUser();
        $project = new LinkProject();
        MapperHelper::assignKey($user, 'id', 7);
        MapperHelper::assignKey($project, 'id', 42);

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $mapper->linkUserProject($user, $project);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(1, $this->logger->summary()['regionEvictions']);
        self::assertFalse($mapper->containsCollection($relation, ['userId' => 7]));
        self::assertFalse($mapper->containsCollection($relation, ['userId' => 8]));
        $this->cacheProjectLists($registry, $relation);

        MapperHelper::assignKey($user, 'id', 8);
        self::assertSame(1, $mapper->unlinkUserProjects($user));
        self::assertSame([['user_id' => 7, 'project_id' => 42]], $this->db->select('SELECT * FROM user_projects'));
        self::assertFalse($mapper->containsCollection($relation, ['userId' => 8]));
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertSame(2, $this->logger->summary()['regionEvictions']);
    }

    public function testDeleteByScalarOwnerKeepsBothListsOnRollback(): void
    {
        $this->db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, user_id INTEGER)');
        $this->db->insert('INSERT INTO projects VALUES (42, 7), (43, 8)');
        $registry = ExampleOrphanRemovalByOwnerCacheRegistry::class;
        $relation = ProjectOwner::class . '::projects';
        $this->cacheProjectLists($registry, $relation);
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(1, $mapper->deleteProjectsByUserId(7));
        self::assertTrue($tx->rollBack());
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($mapper->containsCollection($relation, ['userId' => 7]));
        self::assertTrue($mapper->containsCollection($relation, ['userId' => 8]));

        $tx->beginTransaction();
        self::assertSame(1, $mapper->deleteProjectsByUserId(7));
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame([['id' => 43]], $this->db->select('SELECT id FROM projects'));
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
        self::assertFalse($mapper->containsCollection($relation, ['userId' => 7]));
        self::assertTrue($mapper->containsCollection($relation, ['userId' => 8]));
    }

    public function testDetachByChildAndByOwnerInvalidateDifferentRelations(): void
    {
        $this->db->update('CREATE TABLE user_projects (user_id INTEGER, project_id INTEGER)');
        $this->db->insert('INSERT INTO user_projects VALUES (7, 42), (7, 43), (8, 42)');
        $registry = ExampleDetachCacheRegistry::class;
        $byOwner = DetachUser::class . '::projects';
        $byChild = DetachUser::class . '::projectsByProject';
        $this->cacheProjectLists($registry, $byOwner);
        $this->cacheProjectLists($registry, $byChild);
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        $user = new DetachUser();
        $user->id = 7;
        $project = new DetachProject();
        $project->id = 42;

        self::assertSame(1, $mapper->detachUserProject($user, $project));
        self::assertSame([['project_id' => 43]], $this->db->select('SELECT project_id FROM user_projects WHERE user_id = 7'));
        self::assertFalse($mapper->containsCollection($byChild, ['userId' => 7]));
        self::assertTrue($mapper->containsCollection($byOwner, ['userId' => 7]));
        self::assertTrue($mapper->containsCollection($byChild, ['userId' => 8]));

        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(1, $mapper->detachUserProjects($user, $user->id));
        self::assertSame(1, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(2, $this->logger->summary()['evictions']);
        self::assertSame([['user_id' => 8, 'project_id' => 42]], $this->db->select('SELECT * FROM user_projects'));
        self::assertFalse($mapper->containsCollection($byOwner, ['userId' => 7]));
        self::assertTrue($mapper->containsCollection($byOwner, ['userId' => 8]));
        self::assertSame(0, $this->logger->summary()['regionEvictions']);
    }

    private function batchWriter(): object
    {
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $this->db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT)');
        $this->db->insert('INSERT INTO users VALUES (7), (8), (9), (10)');
        $this->db->insert("INSERT INTO projects VALUES (41, 7, 'A'), (42, NULL, 'B'), (43, 10, 'C')");
        $reader = ExampleUpdateBatchCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
        $reader->findUsers(7, 8);
        $reader->findUsers(9, 10);
        $this->recordQueries();
        return ExampleUpdateBatchCacheRegistry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
    }

    private function project(int $id, ?int $owner): BatchProject
    {
        $project = new BatchProject();
        $project->id = $id;
        $project->userId = $owner;
        $project->name = 'updated';
        return $project;
    }

    public function testBatchCanRemoveAndAssignANullOwnerInTheSameStatement(): void
    {
        $mapper = $this->batchWriter();
        $relation = BatchOwner::class . '::projects';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(2, $mapper->updateProjectsBatch([$this->project(41, null), $this->project(42, 8)]));
        self::assertSame(0, $this->logger->summary()['evictions']);
        $tx->commit();
        self::assertSame(['select', 'select', 'update'], array_column($this->queries, 0));
        self::assertSame(2, $this->logger->summary()['evictions']);
        foreach ([7, 8, 9, 10] as $owner) {
            self::assertSame($owner >= 9, $mapper->containsCollection($relation, ['userId' => $owner]));
        }
        $fresh = ExampleUpdateBatchCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
        [$seven, $eight] = $fresh->findUsers(7, 8);
        self::assertSame([], $seven->projects);
        self::assertSame([42], array_column($eight->projects, 'id'));
        self::assertSame([null, 8, 10], array_column($this->db->select('SELECT user_id FROM projects ORDER BY id'), 'user_id'));
    }

    public function testBatchContinuesValidatingAfterANullOwnerAndRejectsAMissingRowBeforeDml(): void
    {
        $mapper = $this->batchWriter();
        try {
            $mapper->updateProjectsBatch([$this->project(41, null), $this->project(404, 8)]);
            self::fail('No previous row for 404');
        } catch (\UnexpectedValueException $error) {
            self::assertStringContainsString('no row', $error->getMessage());
        }
        self::assertSame(['select', 'select'], array_column($this->queries, 0));
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertSame(7, $this->db->select('SELECT user_id FROM projects WHERE id = 41')[0]['user_id']);
    }

    public function testBatchCapturesNewOwnersAfterTheLastLookup(): void
    {
        $mapper = $this->batchWriter();
        $first = $this->project(41, 8);
        $second = $this->project(43, 10);
        $this->db->setLogger(static function (string $kind, string $sql, ?array $params) use ($first): void {
            if ($kind === 'select' && $params === ['id' => 43]) {
                $first->userId = 9;
            }
        });
        self::assertSame(2, $mapper->updateProjectsBatch([$first, $second]));
        self::assertSame(9, $this->db->select('SELECT user_id FROM projects WHERE id = 41')[0]['user_id']);
        $fresh = ExampleUpdateBatchCacheRegistry::create($this->clients, new SessionContext(), $this->cache);
        [$eight, $nine] = $fresh->findUsers(8, 9);
        self::assertSame([41], array_column($nine->projects, 'id'));
        self::assertSame([], $eight->projects);
        self::assertSame(3, $this->logger->summary()['evictions']);
    }

    public function testMissingBatchPropertyIsNotTreatedAsAnExplicitNull(): void
    {
        $mapper = $this->batchWriter();
        try {
            $mapper->updateProjectsBatch([(object) ['id' => 41, 'name' => 'changed']]);
            self::fail('Missing new owner');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('userId', $error->getMessage());
        }
        self::assertNotContains('update', array_column($this->queries, 0));
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertSame(7, $this->db->select('SELECT user_id FROM projects WHERE id = 41')[0]['user_id']);
    }

    public function testOneShotBatchEvictsEachOldAndNewOwnerOnce(): void
    {
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        $this->db->update('CREATE TABLE projects (id INTEGER PRIMARY KEY, user_id INTEGER, name TEXT)');
        $this->db->insert('INSERT INTO users VALUES (7), (8), (9), (10)');
        $this->db->insert("INSERT INTO projects VALUES (41, 7, 'A'), (42, 8, 'B'), (43, 10, 'C')");
        $registry = ExampleUpdateBatchCacheRegistry::class;
        $relation = BatchOwner::class . '::projects';
        $mapper = $registry::create($this->clients, new SessionContext(), $this->cache, $this->logger);
        [$first, $second] = $mapper->findUsers(7, 8);
        $mapper->findUsers(9, 10);
        foreach ([7, 8, 9, 10] as $owner) {
            self::assertTrue($mapper->containsCollection($relation, ['userId' => $owner]));
        }

        $items = static function () use ($first, $second): \Generator {
            $first->projects[0]->userId = 8;
            yield $first->projects[0];
            $second->projects[0]->userId = 9;
            yield $second->projects[0];
        };
        $this->recordQueries();
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        self::assertSame(2, $mapper->updateProjectsBatch($items()));
        self::assertSame(['select', 'select', 'update'], array_column($this->queries, 0));
        self::assertSame([['id' => 41], ['id' => 42]], [$this->queries[0][1], $this->queries[1][1]]);
        self::assertSame(0, $this->logger->summary()['evictions']);
        self::assertTrue($tx->commit());
        self::assertSame(3, $this->logger->summary()['evictions']);
        foreach ([7, 8, 9] as $owner) {
            self::assertFalse($mapper->containsCollection($relation, ['userId' => $owner]));
        }
        self::assertTrue($mapper->containsCollection($relation, ['userId' => 10]));

        $fresh = $registry::create($this->clients, new SessionContext(), $this->cache);
        [$seven, $eight] = $fresh->findUsers(7, 8);
        [$nine, $ten] = $fresh->findUsers(9, 10);
        self::assertSame([], $seven->projects);
        self::assertSame([41], array_column($eight->projects, 'id'));
        self::assertSame([42], array_column($nine->projects, 'id'));
        self::assertSame([43], array_column($ten->projects, 'id'));
    }
}
