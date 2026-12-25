<?php
declare(strict_types=1);

namespace Test\Performance;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\E2E\User\User;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OptimisticLockException;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;
use Test\Support\TenantUpsert;

interface SplitUpdateRepository
{
    public function updateName(User $user, array $fields): void;

    public function updateEmail(User $user, array $fields): void;
}

final class RevisionedRecord
{
    public int $id = 1;
    public array $changes = [];
    private int $revision = 7;

    public function revisionNumber(): int
    {
        return $this->revision;
    }

    public function applyRevision(int $value): void
    {
        $this->changes[] = $value;
        $this->revision = $value;
    }
}

interface RevisionRepository
{
    public function advance(RevisionedRecord $record): int;
}

/** Exercise the real code generator, mapper and SQL driver without timing assertions. */
final class SqlContractTest extends TestCase
{
    private PdoClient $client;
    private ClientRegistry $clients;
    private array $queries = [];

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('The SQL contract suite requires pdo_sqlite.');
        }
        $this->client = new PdoClient(new SqliteAccess([]), function (string $kind, string $sql): void {
            $this->queries[] = [$kind, $sql];
        });
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->client);
    }

    /** @group security */
    public function testTenantUpsertExecutesOneStatementPerCall(): void
    {
        TenantUpsert::check($this->clients);
    }

    public function testLookupReusesTheManagedObjectUntilClear(): void
    {
        $this->client->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->client->insert("INSERT INTO users VALUES (1, 'Alice')");
        $mapper = $this->mapper('codegen/codegen-user-entity-cache');
        $identity = $mapper->sessionContext()->identityMap;
        $this->queries = [];

        $user = $mapper->getUser(1);
        self::assertSame('Alice', MapperHelper::readKey($user, 'name'));
        self::assertSame($user, $mapper->getUser(1));
        self::assertSame(['select'], array_column($this->queries, 0));
        $identity->clear();
        self::assertNotSame($user, $mapper->getUser(1));
        self::assertSame(['select', 'select'], array_column($this->queries, 0));
    }

    public function testLookupRollsBackOnlyNewKeysAtTheAffectedSavepoint(): void
    {
        $this->client->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->client->insert("INSERT INTO users VALUES (1, 'Alice'), (2, 'Bob')");
        $mapper = $this->mapper('codegen/codegen-user-entity-cache');
        $tx = $this->client->getTransactionManager();
        $tx->beginTransaction();
        $alice = $mapper->getUser(1);
        $tx->beginTransaction();
        $this->client->update("UPDATE users SET name = 'temporary' WHERE id = 2");
        self::assertSame('temporary', MapperHelper::readKey($mapper->getUser(2), 'name'));
        $tx->rollBack();
        $this->queries = [];
        self::assertSame($alice, $mapper->getUser(1));
        $bob = $mapper->getUser(2);
        self::assertSame('Bob', MapperHelper::readKey($bob, 'name'));
        $tx->commit();
        self::assertSame($bob, $mapper->getUser(2));
        self::assertSame(['select'], array_column($this->queries, 0));
    }

    private function graphMapper(): object
    {
        $this->client->update('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $this->client->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
        $this->client->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, body TEXT, post_id INTEGER)');
        $this->client->insert("INSERT INTO users VALUES (1, 'Alice')");
        $this->client->insert("INSERT INTO posts VALUES (1, 'First', 1), (2, 'Empty', 1)");
        $this->client->insert("INSERT INTO comments VALUES (1, 'A', 1), (2, 'B', 1)");
        return $this->mapper('codegen/codegen-post-nested');
    }

    public function testRollbackDropsJoinedEntitiesEvenAfterReleasingASavepoint(): void
    {
        $mapper = $this->graphMapper();
        $identity = $mapper->sessionContext()->identityMap;
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $tx = $this->client->getTransactionManager();
        $tx->beginTransaction();
        $tx->beginTransaction();
        $this->client->update("UPDATE users SET username = 'temporary'");
        $posts = $mapper->findPostsByUser(1);
        $author = MapperHelper::readKey($posts[0], 'author');
        self::assertSame('temporary', MapperHelper::readKey($author, 'username'));
        $tx->commit();
        self::assertCount(5, $identity->getAll());
        self::assertNotNull($snapshots->get($author::class, '1'));
        $tx->rollBack();
        self::assertSame([], $identity->getAll());
        self::assertNull($snapshots->get($author::class, '1'));
        $fresh = $mapper->findPostsByUser(1);
        self::assertSame('Alice', MapperHelper::readKey(MapperHelper::readKey($fresh[0], 'author'), 'username'));
    }

    public function testOneSelectForACompleteGraphIncludingAnEmptyCollection(): void
    {
        $mapper = $this->graphMapper();
        $this->queries = [];

        $posts = $mapper->findPostsByUser(1);
        self::assertCount(2, $posts);
        $author = MapperHelper::readKey($posts[0], 'author');
        self::assertSame('Alice', MapperHelper::readKey($author, 'username'));
        self::assertSame($author, MapperHelper::readKey($posts[1], 'author'));
        $comments = MapperHelper::readKey($posts[0], 'comments');
        self::assertEqualsCanonicalizing(['A', 'B'], array_map(
            static fn(object $comment) => MapperHelper::readKey($comment, 'body'), $comments
        ));
        self::assertSame([], MapperHelper::readKey($posts[1], 'comments'));
        self::assertSame(['select'], array_column($this->queries, 0));
    }

    public function testForeachUsesTheSameBindingsForDirectAndChunkedReads(): void
    {
        $this->client->update('CREATE TABLE archetype_e2e_users_batch (id INTEGER PRIMARY KEY, username TEXT)');
        $this->client->update('CREATE TABLE archetype_e2e_posts_batch (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $this->client->update('CREATE TABLE archetype_e2e_comments_batch (id INTEGER PRIMARY KEY, post_id INTEGER, user_id INTEGER, body TEXT)');
        $this->client->insert("INSERT INTO archetype_e2e_users_batch VALUES (1,'a'),(2,'b'),(3,'c')");
        $this->client->insert("INSERT INTO archetype_e2e_posts_batch VALUES (9,7,'post')");
        $this->client->insert("INSERT INTO archetype_e2e_comments_batch VALUES (10,9,1,'A'),(11,9,2,'B'),(12,9,3,'C')");
        $mapper = $this->mapper('e2e/e2e-post-comments-batch');
        $calls = [];
        $this->client->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });

        $prefix = 'SELECT u.id AS user_id, u.username FROM archetype_e2e_users_batch u WHERE u.id IN ';
        self::assertSame([], $mapper->findUsersByIds([]));
        self::assertSame([[$prefix . '(NULL)', null]], $calls);
        $calls = [];
        $comments = $mapper->findPostsByUser(7)[0]->comments;
        self::assertCount(3, $calls);
        self::assertSame(['userId' => 7], $calls[0][1]);
        self::assertCount(2, $calls[1][1]);
        self::assertCount(1, $calls[2][1]);
        self::assertEqualsCanonicalizing([1, 2, 3], [...array_values($calls[1][1]), ...array_values($calls[2][1])]);
        $authors = array_column($comments, 'author', 'userId');
        self::assertSame('b', $authors[2]->username);
        foreach (array_slice($calls, 1) as [$sql, $bindings]) {
            self::assertSame($prefix . '(:' . implode(',:', array_keys($bindings)) . ')', $sql);
            $calls = [];
            $users = $mapper->findUsersByIds(array_values($bindings));
            self::assertSame([[$sql, $bindings]], $calls);
            self::assertCount(count($bindings), $users);
            foreach ($users as $user) {
                self::assertSame($authors[$user->id], $user);
            }
        }
    }

    public function testBatchReadResolvesTransactionIndependentlyOfChildCount(): void
    {
        $this->client->update('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $this->client->update('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
        $this->client->insert("INSERT INTO posts VALUES (1, 7, 'Post')");
        $tx = $this->client->getTransactionManager();
        $lookups = 0;
        $client = $this->createStub(Client::class);
        $client->method('select')->willReturnCallback($this->client->select(...));
        $client->method('getTransactionManager')->willReturnCallback(static function () use ($tx, &$lookups) {
            $lookups++;
            return $tx;
        });
        $this->clients->register('default', static fn() => $client);
        $mapper = $this->mapper('codegen/codegen-post-select-collection-cache-batch');
        $identity = $mapper->sessionContext()->identityMap;
        $counts = [];
        foreach ([1, 32] as $size) {
            $tx->beginTransaction();
            for ($i = 1; $i <= $size; $i++) {
                $this->client->insert("INSERT INTO comments VALUES ({$i}, 1, 'Body')");
            }
            $lookups = 0;
            $post = $mapper->findPostsByUser(7)[0];
            $counts[] = $lookups;
            self::assertCount($size, $post->comments);
            self::assertCount($size + 1, $identity->getAll());
            $tx->rollBack();
            self::assertSame([], $identity->getAll());
        }
        self::assertSame($counts[0], $counts[1]);
    }

    private function streamMapper(): object
    {
        $this->client->update('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, uuid TEXT)');
        $this->client->insert("INSERT INTO users VALUES (1, 'Alice', 'a'), (2, 'Bob', 'b')");
        $this->queries = [];
        return $this->mapper('codegen/codegen-user-stream');
    }

    public function testManagedStreamCannotPublishRowsAfterItsScopeWasReplaced(): void
    {
        $mapper = $this->streamMapper();
        $identity = $mapper->sessionContext()->identityMap;
        $tx = $this->client->getTransactionManager();
        $tx->beginTransaction();
        $this->client->update("UPDATE users SET username = 'temporary'");
        $stream = $mapper->streamManagedUsers();
        self::assertSame('temporary', MapperHelper::readKey($stream->current(), 'username'));
        $tx->rollBack();
        $tx->beginTransaction();
        try {
            $stream->next();
            self::fail('The cursor published a row from an earlier transaction.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame([], $identity->getAll());
        self::assertTrue($tx->rollBack());
        $fresh = iterator_to_array($mapper->streamManagedUsers());
        self::assertSame('Bob', MapperHelper::readKey($fresh[1], 'username'));
    }

    public function testReadOnlyListAndStreamKeepTheIdentityMapEmpty(): void
    {
        $mapper = $this->streamMapper();
        $identity = $mapper->sessionContext()->identityMap;
        $names = array_map(static fn(object $user) => MapperHelper::readKey($user, 'username'), $mapper->listUsersReadOnly());
        self::assertSame(['Alice', 'Bob'], $names);
        self::assertSame(['select'], array_column($this->queries, 0));
        self::assertSame($names, iterator_to_array($mapper->streamUsernames(), false));
        self::assertSame(['select', 'select'], array_column($this->queries, 0));
        self::assertSame([], $identity->getAll());
    }

    public static function untrackedStreams(): iterable
    {
        yield 'scalar' => ['streamUsernames'];
        yield 'read only objects' => ['streamUsers'];
    }

    /** @dataProvider untrackedStreams */
    public function testUntrackedStreamDoesNotKeepManagedObjectsAlive(string $method): void
    {
        $mapper = $this->streamMapper();
        $users = iterator_to_array($mapper->streamManagedUsers());
        $managed = \WeakReference::create($users[0]);
        $owner = \WeakReference::create($mapper);
        unset($users);
        self::assertNotNull($managed->get());

        $this->queries = [];
        $stream = $mapper->{$method}();
        unset($mapper);
        self::assertNull($owner->get());
        self::assertNull($managed->get());
        self::assertSame([], $this->queries);
        $names = [];
        foreach ($stream as $row) {
            $names[] = is_object($row) ? MapperHelper::readKey($row, 'username') : $row;
        }
        self::assertSame(['Alice', 'Bob'], $names);
        self::assertSame(['select'], array_column($this->queries, 0));
    }

    public function testManagedStreamReleasesItsMapperAtEndOfIteration(): void
    {
        $mapper = $this->streamMapper();
        $identity = $mapper->sessionContext()->identityMap;
        $snapshots = $mapper->sessionContext()->snapshotMap;
        $first = $mapper->listUsersReadOnly()[0];
        $identity->put($first::class, '1', $first);
        $owner = \WeakReference::create($mapper);
        $stream = $mapper->streamManagedUsers();
        unset($mapper);

        $users = iterator_to_array($stream);
        self::assertSame($first, $users[0]);
        self::assertSame($users[1], $identity->get($first::class, '2'));
        self::assertSame('Bob', $snapshots->get($first::class, '2')['username']);
        self::assertNull($owner->get());
    }

    public function testDroppingOrFinishingAStreamClosesEachCursorOnce(): void
    {
        $mapper = $this->streamMapper();
        $unread = $mapper->streamUsernames();
        $paused = $mapper->streamUsers();
        foreach ($paused as $user) {
            self::assertSame('Alice', MapperHelper::readKey($user, 'username'));
            break;
        }
        self::assertSame([], $this->queries);
        unset($unread);
        self::assertSame(['select'], array_column($this->queries, 0));
        unset($paused);
        self::assertSame(['select', 'select'], array_column($this->queries, 0));

        $this->client->delete('DELETE FROM users');
        $this->queries = [];
        $empty = $mapper->streamManagedUsers();
        self::assertSame(['select'], array_column($this->queries, 0));
        self::assertSame([], iterator_to_array($empty));
        self::assertSame(['select'], array_column($this->queries, 0));
    }

    public function testStreamExecutesBeforeIteration(): void
    {
        $mapper = $this->mapper('codegen/codegen-user-stream');
        $this->expectException(\PDOException::class);
        $mapper->streamUsernames();
    }

    public static function failingStreams(): iterable
    {
        yield 'required scalar' => ['streamUsernames', \RuntimeException::class];
        yield 'read only object' => ['streamUsers', \TypeError::class];
        yield 'managed object' => ['streamManagedUsers', \TypeError::class];
    }

    /** @dataProvider failingStreams */
    public function testMappingExceptionReleasesTheCursorAndMapper(string $method, string $error): void
    {
        $mapper = $this->streamMapper();
        $this->client->update('UPDATE users SET username = NULL WHERE id = 2');
        $this->queries = [];
        $stream = $mapper->{$method}();
        $owner = \WeakReference::create($mapper);
        unset($mapper);

        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            iterator_to_array($stream);
            self::fail('Expected an error for a required value.');
        } catch (\RuntimeException|\TypeError $e) {
            self::assertInstanceOf($error, $e);
            self::assertStringContainsStringIgnoringCase('username', $e->getMessage());
            // Both the exception with its argument trace and the failed iterator are still in scope.
            self::assertNull($owner->get());
            self::assertSame(['select'], array_column($this->queries, 0));
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testOnlyTheChangedFieldIsWrittenOnce(): void
    {
        $this->client->update('CREATE TABLE archetype_e2e_users (id INTEGER PRIMARY KEY, email TEXT, name TEXT)');
        $this->client->insert("INSERT INTO archetype_e2e_users VALUES (1, 'a@example.test', 'Alice')");
        $registry = new MapperRegistry([
            User::class => fn(SessionContext $context) => $this->mapper('e2e/e2e-user', $context),
        ]);
        $work = new UnitOfWork($registry, $this->client->getTransactionManager());
        $this->queries = [];
        $mapper = $registry->getMapper(User::class);
        $user = $mapper->getUser(1);
        self::assertSame($user, $mapper->getUser(1));
        $work->flush();
        self::assertSame(['select', 'select'], array_column($this->queries, 0));

        $user->name = 'New';
        $work->flush();
        $work->flush();
        self::assertSame(['select', 'select', 'update'], array_column($this->queries, 0));
        self::assertStringNotContainsString('email', $this->queries[2][1]);
        $work->clearManagedState();
        self::assertSame('New', $mapper->getUser(1)->name);
        self::assertSame(['select', 'select', 'update', 'select'], array_column($this->queries, 0));
    }

    public function testPartialUpdateKeepsUnwrittenValuesInTheSnapshot(): void
    {
        $this->client->update('CREATE TABLE archetype_e2e_users (id INTEGER PRIMARY KEY, email TEXT, name TEXT)');
        $this->client->insert("INSERT INTO archetype_e2e_users VALUES (1, 'a@example.test', 'A'), (2, 'b@example.test', 'B')");
        $registry = new MapperRegistry([
            User::class => fn(SessionContext $context) => $this->mapper('e2e/e2e-user', $context),
        ]);
        $tx = $this->client->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $work->setAutoDetectChanges(false);
        $mapper = $registry->getMapper(User::class);
        $one = $mapper->getUser(1);
        $two = $mapper->getUser(2);
        $one->name = 'First';
        $one->email = 'first@example.test';
        $work->markDirty($one, ['name']);
        $two->name = 'Second';
        $work->markDirty($two);
        $two->email = 'second@example.test';

        $sql = 'SELECT email, name FROM archetype_e2e_users ORDER BY id';
        $namesOnly = [
            ['email' => 'a@example.test', 'name' => 'First'],
            ['email' => 'b@example.test', 'name' => 'Second'],
        ];
        $bothFields = [
            ['email' => 'first@example.test', 'name' => 'First'],
            ['email' => 'second@example.test', 'name' => 'Second'],
        ];
        $this->queries = [];
        $work->flush();
        $nameUpdate = ['update', 'UPDATE archetype_e2e_users SET name = :user__name WHERE id = :user__id'];
        self::assertSame([$nameUpdate, $nameUpdate], $this->queries);
        self::assertSame($namesOnly, $this->client->select($sql));
        $snapshots = $registry->getSnapshotMap();
        self::assertSame($namesOnly[0], $snapshots->get(User::class, '1'));
        self::assertSame($namesOnly[1], $snapshots->get(User::class, '2'));

        $this->queries = [];
        $tx->beginTransaction();
        $work->markDirty($one);
        $work->markDirty($two);
        $work->flush(FlushOptions::joinExisting());
        $emailUpdate = ['update', 'UPDATE archetype_e2e_users SET email = :user__email WHERE id = :user__id'];
        self::assertSame([$emailUpdate, $emailUpdate], $this->queries);
        self::assertSame($bothFields, $this->client->select($sql));
        $tx->rollBack();
        self::assertSame($namesOnly, $this->client->select($sql));
        self::assertSame($namesOnly[0], $snapshots->get(User::class, '1'));
        self::assertSame($namesOnly[1], $snapshots->get(User::class, '2'));

        $this->queries = [];
        $work->setAutoDetectChanges(true);
        $work->flush();
        $work->flush();
        self::assertSame([$emailUpdate, $emailUpdate], $this->queries);
        self::assertSame($bothFields, $this->client->select($sql));
    }

    public function testUpdateChainCombinesOnlyExecutedStatementsWithoutAPriorSnapshot(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Performance\Generated\Split" interface="Test\Performance\SplitUpdateRepository">
              <resultMap id="User" type="Archetype\E2E\User\User" update="updateName,updateEmail">
                <id property="id" column="id"/>
                <result property="name" column="name"/>
                <result property="email" column="email"/>
              </resultMap>
              <update id="updateName">
                UPDATE users <set><if test="fields.name">name = #{user.name}</if></set> WHERE id = #{user.id}
              </update>
              <update id="updateEmail">
                UPDATE contacts <set><if test="fields.email">email = #{user.email}</if></set> WHERE id = #{user.id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $this->client->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $this->client->update('CREATE TABLE contacts (id INTEGER PRIMARY KEY, email TEXT)');
        $this->client->insert("INSERT INTO users VALUES (1, 'old')");
        $this->client->insert("INSERT INTO contacts VALUES (1, 'old@example.test')");
        $context = new SessionContext();
        $registry = new MapperRegistry([
            User::class => Generated\Split\SplitRegistry::create($this->clients, $context),
        ], $context);
        $work = new UnitOfWork($registry, $this->client->getTransactionManager());
        $user = new User();
        $user->id = 1;
        $user->name = 'new';
        $user->email = 'new@example.test';
        $name = ['update', 'UPDATE users SET name = :user__name WHERE id = :user__id'];
        $email = ['update', 'UPDATE contacts SET email = :user__email WHERE id = :user__id'];

        $this->queries = [];
        $work->markDirty($user, ['name']);
        $work->flush();
        self::assertSame([$name], $this->queries);
        self::assertSame(['name' => 'new'], $registry->getSnapshotMap()->get(User::class, '1'));
        $user->name = 'last';
        $work->markDirty($user);
        $work->flush();
        $work->markDirty($user);
        $work->flush();
        self::assertSame([$name, $name, $email], $this->queries);
        $expected = ['name' => 'last', 'email' => 'new@example.test'];
        self::assertSame($expected, $registry->getSnapshotMap()->get(User::class, '1'));
        self::assertSame([$expected], $this->client->select('SELECT name, email FROM users JOIN contacts USING (id)'));
    }

    public function testVersionUndoUsesMappedSetterAndStatementClient(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Performance\Generated\Revision" interface="Test\Performance\RevisionRepository">
              <resultMap id="Record" type="Test\Performance\RevisionedRecord" update="advance">
                <id property="id" column="id"/>
                <result property="revision" column="rev" readAccess="getter" getter="revisionNumber"
                        writeAccess="setter" setter="applyRevision"/>
              </resultMap>
              <update id="advance" client="writer" optimisticLock="true" versionProperty="revision">
                UPDATE records SET rev = #{record.revision} + 1 WHERE id = #{record.id} AND rev = #{record.revision}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $this->client->update('CREATE TABLE records (id INTEGER PRIMARY KEY, rev INTEGER)');
        $this->client->insert('INSERT INTO records VALUES (1, 7)');
        $clients = new ClientRegistry();
        $clients->register('writer', fn() => $this->client);
        $mapper = Generated\Revision\RevisionRegistry::create($clients, new SessionContext());
        $record = new RevisionedRecord();
        $tx = $this->client->getTransactionManager();
        $tx->beginTransaction();
        $mapper->updateGraph($record);
        self::assertSame(8, $record->revisionNumber());
        $tx->rollBack();
        self::assertSame(7, $record->revisionNumber());
        $mapper->updateGraph($record);
        self::assertSame([8, 7, 8], $record->changes);
        self::assertSame(8, $this->client->select('SELECT rev FROM records')[0]['rev']);
    }

    public static function optimisticUpdates(): iterable
    {
        yield 'full' => ['optimistic-lock', \Archetype\Codegen\User\ExampleOptimistic\User::class, null];
        yield 'partial' => ['optimistic-lock-fields', \Archetype\Codegen\User\ExampleOptimisticFields\User::class, ['name']];
    }

    /** @dataProvider optimisticUpdates */
    public function testOptimisticVersionIsPartOfTheWrittenSnapshot(string $fixture, string $class, ?array $fields): void
    {
        [$registry, $work, $entity] = $this->optimisticWork($fixture, $class);
        $this->queries = [];
        MapperHelper::assignKey($entity, 'name', 'B');
        $work->markDirty($entity, $fields);
        $work->flush();
        $work->markDirty($entity);
        $work->flush();
        self::assertSame(['update'], array_column($this->queries, 0));
        $expected = ['name' => 'B', 'version' => 3];
        self::assertSame($expected, $this->client->select('SELECT name, version FROM users WHERE id = 1')[0]);
        self::assertSame($expected, $registry->getSnapshotMap()->get($entity::class, '1'));

        $this->client->update("UPDATE users SET name = 'other', version = 4 WHERE id = 1");
        MapperHelper::assignKey($entity, 'name', 'stale');
        $work->markDirty($entity, $fields);
        try {
            $work->flush();
            self::fail('Expected a conflict on a stale version.');
        } catch (OptimisticLockException $e) {
            self::assertSame('Optimistic lock failed for ' . $entity::class . ' in updateUser', $e->getMessage());
        }
        self::assertSame(3, MapperHelper::readKey($entity, 'version'));
        self::assertSame($expected, $registry->getSnapshotMap()->get($entity::class, '1'));
        self::assertSame(['name' => 'other', 'version' => 4], $this->client->select('SELECT name, version FROM users WHERE id = 1')[0]);
    }

    public static function optimisticRollbacks(): iterable
    {
        foreach (self::optimisticUpdates() as $name => $args) {
            foreach (['outer', 'twice', 'savepoint', 'released'] as $scope) {
                yield $name . ' ' . $scope => [...$args, $scope];
            }
        }
    }

    /** @dataProvider optimisticRollbacks */
    public function testVersionFollowsTransactionBoundaries(
        string $fixture,
        string $class,
        ?array $fields,
        string $scope
    ): void {
        [$registry, $work, $entity] = $this->optimisticWork($fixture, $class);
        $tx = $this->client->getTransactionManager();
        $tx->beginTransaction();
        MapperHelper::assignKey($entity, 'name', 'B');
        $work->markDirty($entity, $fields);
        $work->flush(FlushOptions::joinExisting());
        self::assertSame(3, MapperHelper::readKey($entity, 'version'));
        if ($scope !== 'outer') {
            if ($scope !== 'twice') {
                $tx->beginTransaction();
            }
            MapperHelper::assignKey($entity, 'name', 'C');
            $work->markDirty($entity, $fields);
            $work->flush(FlushOptions::joinExisting());
            self::assertSame(4, MapperHelper::readKey($entity, 'version'));
            if ($scope === 'released') {
                $tx->commit();
            }
        }

        $tx->rollBack();
        if ($scope === 'savepoint') {
            $tx->commit();
        }
        $version = $scope === 'savepoint' ? 3 : 2;
        $name = $scope === 'outer' ? 'B' : 'C';
        $old = ['name' => $scope === 'savepoint' ? 'B' : 'A', 'version' => $version];
        $read = 'SELECT name, version FROM users WHERE id = 1';
        self::assertSame($old, $this->client->select($read)[0]);
        self::assertSame($old, $registry->getSnapshotMap()->get($class, '1'));
        self::assertSame($version, MapperHelper::readKey($entity, 'version'));
        self::assertSame($name, MapperHelper::readKey($entity, 'name'));

        $work->markDirty($entity);
        $work->flush();
        $written = ['name' => $name, 'version' => $version + 1];
        self::assertSame($written, $this->client->select($read)[0]);
        self::assertSame($written, $registry->getSnapshotMap()->get($class, '1'));
        self::assertSame($version + 1, MapperHelper::readKey($entity, 'version'));
    }

    /** @dataProvider optimisticUpdates */
    public function testRetryUsesTheOriginalVersionForEachRow(string $fixture, string $class, ?array $fields): void
    {
        $pdo = new \Pdo\Sqlite('sqlite::memory:');
        $this->client = new PdoClient(new SqliteAccess([]), pdoFactory: static fn() => $pdo);
        [$registry, $work, $first] = $this->optimisticWork($fixture, $class);
        $this->client->insert("INSERT INTO users VALUES (2, 'A', 2)");
        $second = clone $first;
        MapperHelper::assignKey($second, 'id', 2);
        $work->snapshot($second);
        $count = 0;
        $pdo->createFunction('fail_second_update', static function () use (&$count): void {
            if (++$count === 2) {
                throw new \PDOException('Simulated serialization failure', 40001);
            }
        }, 0);
        $pdo->exec('CREATE TRIGGER retry_once AFTER UPDATE ON users BEGIN SELECT fail_second_update(); END');
        foreach ([$first, $second] as $entity) {
            MapperHelper::assignKey($entity, 'name', 'B');
            $work->markDirty($entity, $fields);
        }
        $work->flush();

        self::assertSame(1, $work->retryStats()['lastFlushRetries']);
        self::assertSame(4, $count);
        $expected = ['name' => 'B', 'version' => 3];
        self::assertSame([$expected, $expected], $this->client->select('SELECT name, version FROM users ORDER BY id'));
        foreach ([1 => $first, 2 => $second] as $id => $entity) {
            self::assertSame(3, MapperHelper::readKey($entity, 'version'));
            self::assertSame($expected, $registry->getSnapshotMap()->get($class, (string)$id));
        }
    }

    /** @return array{MapperRegistry, UnitOfWork, object} */
    private function optimisticWork(string $fixture, string $class): array
    {
        $this->client->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, version INTEGER)');
        $this->client->insert("INSERT INTO users VALUES (1, 'A', 2)");
        $entity = new $class();
        foreach (['id' => 1, 'name' => 'A', 'version' => 2] as $field => $value) {
            MapperHelper::assignKey($entity, $field, $value);
        }
        $registry = new MapperRegistry([
            $entity::class => fn(SessionContext $context) => $this->mapper('examples/' . $fixture, $context),
        ]);
        $work = new UnitOfWork($registry, $this->client->getTransactionManager());
        $work->snapshot($entity);
        return [$registry, $work, $entity];
    }

    public function testRollbackRestoresSnapshotsForMixedFieldMasks(): void
    {
        $this->client->update('CREATE TABLE archetype_e2e_users (id INTEGER PRIMARY KEY, email TEXT, name TEXT)');
        $this->client->insert("INSERT INTO archetype_e2e_users VALUES (1, 'a@example.test', 'A'), (2, 'b@example.test', 'B')");
        $registry = new MapperRegistry([
            User::class => fn(SessionContext $context) => $this->mapper('e2e/e2e-user', $context),
        ]);
        $tx = $this->client->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $mapper = $registry->getMapper(User::class);
        $one = $mapper->getUser(1);
        $two = $mapper->getUser(2);
        $one->name = 'First';
        $two->name = 'Second';
        $two->email = 'new@example.test';

        $read = 'SELECT email, name FROM archetype_e2e_users ORDER BY id';
        $before = $this->client->select($read);
        $after = [
            ['email' => 'a@example.test', 'name' => 'First'],
            ['email' => 'new@example.test', 'name' => 'Second'],
        ];
        $expected = [
            ['update', 'UPDATE archetype_e2e_users SET name = :user__name WHERE id = :user__id'],
            ['update', 'UPDATE archetype_e2e_users SET email = :user__email,name = :user__name WHERE id = :user__id'],
        ];
        $this->queries = [];
        $tx->beginTransaction();
        $work->flush(FlushOptions::joinExisting());
        self::assertSame($expected, $this->queries);
        self::assertSame($after, $this->client->select($read));
        $tx->rollBack();
        self::assertSame($before, $this->client->select($read));

        $this->queries = [];
        $work->flush();
        $work->flush();
        self::assertSame($expected, $this->queries);
        self::assertSame($after, $this->client->select($read));
    }

    private function mapper(string $fixture, SessionContext $context = new SessionContext()): object
    {
        $root = dirname(__DIR__, 2);
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents($root . '/tests/fixtures/xml/' . $fixture . '.xml'));
        $draft->mapper->setClassPrefix('SqlContract');
        $mapping = (new MappingCompiler())->compileDraft($draft);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $registry = $mapping->mapper->getNamespace() . '\\SqlContractRegistry';
        return $registry::create($this->clients, $context);
    }
}
