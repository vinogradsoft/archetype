<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\AfterCommitException;
use Archetype\Database\AfterRollbackException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\CompositeTransactionManager;
use Archetype\Database\PdoClient;
use Archetype\Database\RetryPolicy;
use Archetype\E2E\User\User;
use Archetype\E2E\User\UserMapper;
use Archetype\E2E\User\UserRegistry;
use Archetype\Event\EventManager;
use Archetype\Event\Events;
use Archetype\Mapper\FlushOptions;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

/** @requires extension pdo_sqlite */
final class UnitOfWorkTransactionIntegrationTest extends TestCase
{
    private PdoClient $db;
    private MapperRegistry $registry;
    private UserMapper $mapper;
    private UnitOfWork $work;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $mapping = (new MappingCompiler())->compileFile($root . '/tests/fixtures/xml/e2e/e2e-user.xml');
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->db->update('CREATE TABLE archetype_e2e_users (id INTEGER PRIMARY KEY, email TEXT, name TEXT)');
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (1, 'old@example.test', 'old')");
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $context = new SessionContext();
        $this->mapper = UserRegistry::create($clients, $context);
        $this->registry = new MapperRegistry([User::class => $this->mapper], $context);
        $this->work = new UnitOfWork($this->registry, $this->db->getTransactionManager());
    }

    public function testRetryCannotWriteIntoAReplacementParentTransaction(): void
    {
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->work->add($this->newUser(1));
        $this->work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $inserts = 0;
        $this->db->setLogger(function (string $kind) use ($tx, &$inserts): void {
            if ($kind !== 'insert' || ++$inserts !== 1) {
                return;
            }
            $tx->addAfterRollbackCallback(function () use ($tx): void {
                $tx->rollBack();
                $tx->beginTransaction();
                $this->db->update("UPDATE archetype_e2e_users SET name = 'replacement'");
            });
        });
        try {
            $this->work->flush();
            self::fail('Expected the duplicate key error.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame(['replacement'], $this->storedNames());
        self::assertSame(1, $inserts);
        self::assertSame(0, $this->work->retryStats()['lastFlushRetries']);
        self::assertSame(1, $this->work->pendingCount());
        self::assertTrue($tx->rollBack());
    }

    public function testRetryRechecksTheQueuedKeyAfterRollbackCallbacks(): void
    {
        $duplicate = $this->newUser(1);
        $this->work->add($duplicate);
        $this->work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $this->db->getTransactionManager()->addAfterRollbackCallback(static function () use ($duplicate): void {
            $duplicate->id = 2;
        });
        try {
            $this->work->flush();
            self::fail('The retry inserted a different row.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Scheduled entity identifier changed', $error->getMessage());
        }
        self::assertSame([], $this->db->select('SELECT id FROM archetype_e2e_users WHERE id = 2'));
        self::assertSame(0, $this->work->retryStats()['lastFlushRetries']);
    }

    public function testClearingTheQueueDuringRollbackCannotTurnAFailureIntoAnEmptySuccess(): void
    {
        $this->work->add($this->newUser(1));
        $this->work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $this->db->getTransactionManager()->addAfterRollbackCallback($this->work->clear(...));
        try {
            $this->work->flush();
            self::fail('The failed batch was discarded.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(0, $this->work->retryStats()['lastFlushRetries']);
    }

    public function testRetryDoesNotReplaceAnInsertWithWorkScheduledByARollbackHook(): void
    {
        $duplicate = $this->newUser(1);
        $this->work->add($duplicate);
        $this->work->setRetryPolicy(new RetryPolicy(maxRetries: 1, sqlStates: ['23000']));
        $this->db->getTransactionManager()->addAfterRollbackCallback(function () use ($duplicate): void {
            $this->work->remove($duplicate);
            $this->work->add($this->newUser(2));
        });
        try {
            $this->work->flush();
            self::fail('The retry executed a replacement batch.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame([], $this->db->select('SELECT id FROM archetype_e2e_users WHERE id = 2'));
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame('user2', $this->mapper->getUser(2)->name);
    }

    public function testWithTransactionPreservesBothTheOperationAndRollbackErrors(): void
    {
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $this->db);
        $failure = new \LogicException('operation failed');
        $restore = new \RuntimeException('callback failed');
        try {
            $clients->withTransaction(['default'], function () use ($failure, $restore): void {
                $this->db->getTransactionManager()->addAfterRollbackCallback(static fn() => throw $restore);
                $this->db->delete('DELETE FROM archetype_e2e_users');
                throw $failure;
            });
            self::fail('The callback must report its failure.');
        } catch (AfterRollbackException $error) {
            self::assertSame($failure, $error->getPrevious());
            self::assertSame($restore, $error->callbackFailure);
        }
        self::assertSame('old', $this->mapper->getUser(1)->name);
    }

    public function testAutomaticTrackingPropagatesMapperFactoryFailureAndCanBeRetried(): void
    {
        $user = $this->mapper->getUser(1);
        $user->name = 'edited';
        $failure = new \RuntimeException('Mapper dependency unavailable');
        $calls = 0;
        $registry = new MapperRegistry(
            [User::class => function () use (&$calls, $failure): UserMapper {
                return ++$calls === 1 ? throw $failure : $this->mapper;
            }],
            $this->mapper->sessionContext(),
        );
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $caught = null;
        try {
            $work->flush();
        } catch (\RuntimeException $error) {
            $caught = $error;
        }
        self::assertSame($failure, $caught, 'Flush silently skipped an edited entity.');
        self::assertSame(['old'], $this->storedNames());
        $work->flush();
        self::assertSame(['edited'], $this->storedNames());
        self::assertSame(2, $calls);
    }

    public function testSharedMapCanContainUnregisteredAndReadOnlyClasses(): void
    {
        $identity = $this->registry->getIdentityMap();
        $identity->put('Other', '1', new \stdClass());
        $identity->put('ReadOnly', '2', new \ArrayObject());
        $registry = new MapperRegistry(
            [\ArrayObject::class => new \stdClass(), User::class => $this->mapper],
            $this->mapper->sessionContext(),
        );
        $work = new UnitOfWork($registry, $this->db->getTransactionManager());
        $this->mapper->getUser(1)->name = 'edited';
        $work->flush();
        self::assertSame(['edited'], $this->storedNames());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not implement WriteGraphMapper');
        $work->persist(new \ArrayObject());
    }

    public function testMissingWriterCannotLeaveAPartiallyExecutedBatch(): void
    {
        $context = $this->mapper->sessionContext();
        $other = (object) ['name' => 'before'];
        $context->identityMap->put(\stdClass::class, '9', $other);
        $context->snapshotMap->put(\stdClass::class, '9', ['name' => 'before']);
        $this->work->add($this->newUser(2));
        $other->name = 'after';
        try {
            $this->work->flush(FlushOptions::withoutTransaction());
            self::fail('An insert ran before the missing writer was detected.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('stdClass', $error->getMessage());
            self::assertStringContainsString('not registered', $error->getMessage());
        }
        self::assertSame(['old'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
        $other->name = 'before';
        $this->work->flush();
        self::assertSame(['old', 'user2'], $this->storedNames());
    }

    public function testDisabledAutomaticTrackingChecksOnlyRequestedOperations(): void
    {
        $user = $this->mapper->getUser(1);
        $work = new UnitOfWork(new MapperRegistry([], $this->mapper->sessionContext()), $this->db->getTransactionManager());
        $work->setAutoDetectChanges(false);
        $user->name = 'edited';
        $work->flush();
        self::assertSame(['old'], $this->storedNames());
        foreach (['add', 'persist', 'markDirty', 'remove', 'persistAll', 'removeAll'] as $operation) {
            try {
                $work->{$operation}(str_ends_with($operation, 'All') ? [$user] : $user);
                self::fail("Accepted {$operation} without a mapper.");
            } catch (\RuntimeException $error) {
                self::assertStringContainsString(User::class, $error->getMessage());
                self::assertStringContainsString('not registered', $error->getMessage());
            }
        }
        self::assertSame(0, $work->pendingCount());
        self::assertSame(['old'], $this->storedNames());
    }

    public function testAutomaticChangeTrackingCannotRedirectAnUpdateToAnotherRow(): void
    {
        $user = $this->mapper->getUser(1);
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'other@example.test', 'other')");
        $user->id = 2;
        $user->name = 'changed';
        try {
            $this->work->flush();
            self::fail('An identity change must fail before writing.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old', 'other'], $this->storedNames());
        $user->id = 1;
        $this->work->flush();
        self::assertSame(['changed', 'other'], $this->storedNames());
    }

    public function testDeferredCommitFailureCannotRollBackAnExistingParentTransaction(): void
    {
        $clients = new ClientRegistry();
        $clients->register('parent', fn() => $this->db);
        $clients->register('child', static fn() => new PdoClient(new SqliteAccess([])));
        $child = $clients->get('child');
        $child->update('PRAGMA foreign_keys = ON');
        $child->update('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $child->update('CREATE TABLE children (parent_id INTEGER REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)');
        $outer = $this->db->getTransactionManager();
        $outer->beginTransaction();
        $this->db->update("UPDATE archetype_e2e_users SET name = 'before'");
        try {
            $clients->withTransaction(['parent', 'child'], static function () use ($child): void {
                $child->insert('INSERT INTO children VALUES (7)');
            });
            self::fail('The deferred constraint must fail at commit.');
        } catch (\RuntimeException $error) {
            self::assertInstanceOf(\PDOException::class, $error->getPrevious());
        }
        self::assertSame(1, $outer->getLevel());
        self::assertSame(['before'], $this->storedNames());
        self::assertSame(0, $child->getTransactionManager()->getLevel());
        self::assertSame([], $child->select('SELECT * FROM children'));
        self::assertTrue($outer->rollBack());
        self::assertSame(['old'], $this->storedNames());
    }

    public static function queuedWrites(): iterable
    {
        yield ['persist', FlushOptions::perFlush()];
        yield ['markDirty', FlushOptions::fastSingleStatement()];
        yield ['remove', FlushOptions::fastSingleStatement()];
        yield ['add', FlushOptions::withoutTransaction()];
    }

    /** @dataProvider queuedWrites */
    public function testQueuedWritesKeepTheirOriginalIdentity(string $action, FlushOptions $options): void
    {
        $this->work->setAutoDetectChanges(false);
        $user = $this->newUser($action === 'add' ? 2 : 1);
        $this->work->{$action}($user);
        $user->id = $action === 'add' ? 3 : 2;
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'other@example.test', 'other')");
        try {
            $this->work->flush($options);
            self::fail('The scheduled identity must be checked before writing.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old', 'other'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
    }

    public static function lateIdentityChanges(): iterable
    {
        yield 'insert' => ['add', 2, 4];
        yield 'update' => ['persist', 1, 4];
        yield 'delete' => ['remove', 1, 4];
    }

    /** @dataProvider lateIdentityChanges */
    public function testEarlierSqlCannotRedirectALaterDetachedWrite(string $operation, int $from, int $to): void
    {
        if ($operation !== 'add') {
            $this->db->insert("INSERT INTO archetype_e2e_users VALUES (4, 'other@example.test', 'other')");
        }
        $next = $this->newUser($from);
        $this->work->add($this->newUser(3));
        $this->work->{$operation}($next);
        $this->db->setLogger(function (string $kind) use ($next, $to): void {
            if ($kind === 'insert') {
                $this->db->setLogger(null);
                $next->id = $to;
            }
        });

        try {
            $this->work->flush();
            self::fail('The second operation changed its scheduled target.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame($operation === 'add' ? ['old'] : ['old', 'other'], $this->storedNames());
        self::assertSame(2, $this->work->pendingCount());
    }

    public function testManualTrackingCannotDeleteAnotherRowByChangingAManagedId(): void
    {
        $this->work->setAutoDetectChanges(false);
        $user = $this->mapper->getUser(1);
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'other@example.test', 'other')");
        $user->id = 2;
        try {
            $this->work->remove($user);
            $this->work->flush();
            self::fail('A managed object cannot change identity in manual mode.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old', 'other'], $this->storedNames());
    }

    public function testPreUpdateCannotChangeTheScheduledKeyAfterChangeDetection(): void
    {
        $user = $this->mapper->getUser(1);
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'other@example.test', 'other')");
        $user->name = 'changed';
        $events = new EventManager();
        $events->addEventListener(Events::PRE_UPDATE, static function () use ($user): void {
            $user->id = 2;
        });
        $this->work->setEventManager($events);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('identifier changed');
        try {
            $this->work->flush(FlushOptions::withoutTransaction());
        } finally {
            self::assertSame(['old', 'other'], $this->storedNames());
        }
    }

    /** @dataProvider explicitIdentityOperations */
    public function testChangedIdentityCannotBypassFlushChecks(string $operation): void
    {
        $user = $this->mapper->getUser(1);
        $user->id = 2;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('identifier changed');
        if (str_ends_with($operation, 'All')) {
            $this->work->{$operation}([$user], static fn() => self::fail('Must reject before bulk SQL.'), bulkThreshold: 1);
        } else {
            $this->work->{$operation}($user);
        }
    }

    public static function explicitIdentityOperations(): iterable
    {
        yield ['snapshot'];
        yield ['attach'];
        yield ['merge'];
        yield ['persistAll'];
        yield ['removeAll'];
    }

    public static function directGraphWrites(): iterable
    {
        yield ['insertGraph'];
        yield ['updateGraph'];
        yield ['updateUserFields', ['name' => true]];
        yield ['deleteGraph'];
    }

    /** @dataProvider directGraphWrites */
    public function testDirectGraphWriteChecksTheManagedKeyBeforeSql(string $method, ?array $fields = null): void
    {
        $user = $this->mapper->getUser(1);
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'other@example.test', 'other')");
        $user->id = $method === 'insertGraph' ? 3 : 2;
        $user->name = 'changed';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('identifier changed');
        try {
            $this->mapper->{$method}($user, ...($fields === null ? [] : [$fields]));
        } finally {
            self::assertSame(['old', 'other'], $this->storedNames());
        }
    }

    /** @dataProvider directGraphWrites */
    public function testGraphChecksItsOwnIdentifierAfterSql(string $method, ?array $fields = null): void
    {
        $this->work->setAutoDetectChanges(false);
        $user = $this->newUser($method === 'insertGraph' ? 2 : 1);
        $this->db->setLogger(function () use ($user): void {
            $this->db->setLogger(null);
            $user->id = 3;
        });
        try {
            $this->work->transactional(function () use ($method, $user, $fields): void {
                $this->mapper->{$method}($user, ...($fields === null ? [] : [$fields]));
            });
            self::fail('The observer changed the current write target.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old'], $this->storedNames());
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '2'));
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '3'));
        self::assertSame(0, $this->db->getTransactionManager()->getLevel());
    }

    public static function snapshotWrites(): iterable
    {
        yield 'insert' => ['add'];
        yield 'full update' => ['persist'];
        yield 'field update' => ['markDirty'];
    }

    /** @dataProvider snapshotWrites */
    public function testSnapshotUsesValuesSentToSqlBeforeTheObserverRan(string $method): void
    {
        $user = $method === 'add' ? $this->newUser(2) : $this->mapper->getUser(1);
        $user->name = 'written';
        $this->work->{$method}($user);
        $this->db->setLogger(function () use ($user): void {
            $this->db->setLogger(null);
            $user->name = 'next edit';
        });
        $this->work->flush();
        $key = (string)$user->id;
        self::assertSame('next edit', $user->name);
        self::assertSame('written', $this->registry->getSnapshotMap()->get(User::class, $key)['name']);
        self::assertSame($method === 'add' ? ['old', 'written'] : ['written'], $this->storedNames());
        $this->work->flush();
        self::assertSame($method === 'add' ? ['old', 'next edit'] : ['next edit'], $this->storedNames());
    }

    public function testQueryObserverCannotPublishRowsFromAReplacedTransaction(): void
    {
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->update("UPDATE archetype_e2e_users SET name = 'temporary' WHERE id = 1");
        $this->db->setLogger(function () use ($tx): void {
            $this->db->setLogger(null);
            $tx->rollBack();
            $tx->beginTransaction();
        });

        try {
            $this->mapper->getUser(1);
            self::fail('Rows from a rolled back transaction reached the mapper.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame([], $this->registry->getIdentityMap()->getAll());
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '1'));
        self::assertSame(1, $tx->getLevel());
        self::assertSame('old', $this->mapper->getUser(1)->name);
        self::assertTrue($tx->rollBack());
    }

    public function testRollbackDropsAnEntityFirstLoadedFromUncommittedRows(): void
    {
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->update("UPDATE archetype_e2e_users SET name = 'temporary' WHERE id = 1");
        $temporary = $this->mapper->getUser(1);
        self::assertSame('temporary', $temporary->name);
        self::assertSame($temporary, $this->mapper->getUser(1));
        $tx->rollBack();

        self::assertSame(['old'], $this->storedNames());
        $fresh = $this->mapper->getUser(1);
        self::assertSame('old', $fresh->name);
        self::assertNotSame($temporary, $fresh);
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
    }

    public function testDetachedSnapshotCannotHideChangesOfAManagedObject(): void
    {
        $managed = $this->mapper->getUser(1);
        $managed->name = 'edited';
        try {
            $this->work->snapshot(clone $managed);
            self::fail('Only the managed instance can reset its baseline.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('different instance', $error->getMessage());
        }
        $this->work->flush();
        self::assertSame(['edited'], $this->storedNames());
    }

    public function testAttachingTheSameInstanceTwicePreservesPendingEdits(): void
    {
        $user = $this->mapper->getUser(1);
        $user->name = 'edited';
        $this->work->attach($user);
        $this->work->flush();
        self::assertSame(['edited'], $this->storedNames());
        self::assertSame($user, $this->mapper->getUser(1));
    }

    public function testDirectGraphWritesAreNotRepeatedByTheNextFlush(): void
    {
        $this->db->update('CREATE TABLE audit (name TEXT)');
        $this->db->update('CREATE TRIGGER log_update AFTER UPDATE ON archetype_e2e_users
            BEGIN INSERT INTO audit VALUES (NEW.name); END');
        $user = $this->newUser(2);
        $this->mapper->insertGraph($user);
        $this->work->flush();
        self::assertSame([], $this->db->select('SELECT name FROM audit'));

        $user->name = 'written';
        $this->mapper->updateGraph($user);
        $this->work->flush();
        self::assertSame([['name' => 'written']], $this->db->select('SELECT name FROM audit'));
    }

    public function testDirectPartialWriteTracksOnlySavedFieldsAndRestoresThemOnRollback(): void
    {
        $user = $this->mapper->getUser(1);
        $store = $this->registry->getSnapshotMap();
        $before = $store->get(User::class, '1');
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $user->name = 'written';
        $user->email = 'unsaved@example.test';
        $this->mapper->updateGraph($user, ['name' => true]);
        self::assertSame(array_replace($before, ['name' => 'written']), $store->get(User::class, '1'));
        $tx->rollBack();
        self::assertSame($before, $store->get(User::class, '1'));
        $this->work->flush();
        self::assertSame([['name' => 'written', 'email' => 'unsaved@example.test']],
            $this->db->select('SELECT name, email FROM archetype_e2e_users'));
    }

    public function testDifferentInstancesCannotContributeFieldsToTheSameUpdate(): void
    {
        $one = $this->newUser(1);
        $two = $this->newUser(1);
        $two->email = 'second@example.test';
        $this->work->markDirty($one, ['name']);
        try {
            $this->work->markDirty($two, ['email']);
            self::fail('A field mask must belong to a single instance.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('different instance', $error->getMessage());
        }
        $this->work->flush();
        self::assertSame([['name' => 'user1', 'email' => 'old@example.test']],
            $this->db->select('SELECT name, email FROM archetype_e2e_users'));
    }

    public static function combinedUpdates(): iterable
    {
        yield 'partial then full' => [['name'], null];
        yield 'full then partial' => [null, ['email']];
        yield 'two partial masks' => [['name'], ['email']];
    }

    /** @dataProvider combinedUpdates */
    public function testCombinedRequestsWriteAllScheduledFieldsOnce(?array $first, ?array $second): void
    {
        $user = $this->newUser(1);
        $updates = 0;
        $this->db->setLogger(static function (string $kind) use (&$updates): void {
            if ($kind === 'update') {
                ++$updates;
            }
        });
        foreach ([$first, $second] as $fields) {
            if ($fields === null) {
                $this->work->persist($user);
            } else {
                $this->work->markDirty($user, $fields);
            }
        }
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame([['name' => 'user1', 'email' => 'user1@example.test']],
            $this->db->select('SELECT name, email FROM archetype_e2e_users'));
        $this->work->flush();
        self::assertSame(1, $updates);
    }

    public function testCancelledInsertDoesNotLeaveAPartialUpdateMask(): void
    {
        $user = $this->newUser(1);
        $this->work->add($user);
        $this->work->markDirty($user, ['name']);
        $this->work->remove($user);
        self::assertSame(0, $this->work->pendingCount());
        $this->work->persist($this->newUser(1));
        $this->work->flush();
        self::assertSame([['name' => 'user1', 'email' => 'user1@example.test']],
            $this->db->select('SELECT name, email FROM archetype_e2e_users'));
    }

    /** @dataProvider detachedWrites */
    public function testDetachedWriteCannotBeUndoneByTheNextFlush(bool $partial): void
    {
        $managed = $this->mapper->getUser(1);
        $copy = clone $managed;
        $copy->name = 'from copy';
        if ($partial) {
            $this->work->markDirty($copy, ['name']);
        } else {
            $this->work->persist($copy);
        }
        $this->work->flush();
        self::assertSame(['from copy'], $this->storedNames());
        $this->work->flush();
        self::assertSame(['from copy'], $this->storedNames());
        self::assertSame('from copy', $this->mapper->getUser(1)->name);
    }

    public static function detachedWrites(): iterable
    {
        yield 'full' => [false];
        yield 'partial' => [true];
    }

    /** @return list<string> */
    private function storedNames(): array
    {
        return array_column($this->db->select('SELECT name FROM archetype_e2e_users ORDER BY id'), 'name');
    }

    public static function writeModes(): iterable
    {
        yield 'per flush' => [FlushOptions::perFlush()];
        yield 'join caller' => [FlushOptions::joinExisting()];
        yield 'no envelope' => [FlushOptions::withoutTransaction()];
    }

    /** @dataProvider writeModes */
    public function testWritesScheduledDuringSqlWaitForTheNextFlush(FlushOptions $options): void
    {
        $tx = $this->db->getTransactionManager();
        if ($options->transactionScope() === FlushOptions::TRANSACTION_JOIN_EXISTING) {
            $tx->beginTransaction();
        }
        $old = $this->mapper->getUser(1);
        $this->db->setLogger(function (string $kind) use ($old): void {
            if ($kind === 'insert') {
                $this->db->setLogger(null);
                $this->work->add($this->newUser(3));
                $this->work->remove($old);
            }
        });
        $this->work->add($this->newUser(2));
        $this->work->flush($options);
        self::assertSame(['old', 'user2'], $this->storedNames());
        self::assertSame(2, $this->work->pendingCount());
        $this->work->flush($options);
        self::assertSame(['user2', 'user3'], $this->storedNames());
        self::assertSame(0, $this->work->pendingCount());
        if ($tx->getLevel() > 0) {
            $tx->rollBack();
        }
    }

    /** @dataProvider writeModes */
    public function testFailedBulkDiscardsWorkQueuedByItsCallback(FlushOptions $options): void
    {
        $tx = $this->db->getTransactionManager();
        $outer = $options->transactionScope() === FlushOptions::TRANSACTION_JOIN_EXISTING;
        if ($outer) {
            $tx->beginTransaction();
        }
        $failure = new \RuntimeException('cancel bulk');
        try {
            $this->work->persistAll([$this->newUser(1)], function () use ($failure): void {
                $this->work->add($this->newUser(3));
                throw $failure;
            }, bulkThreshold: 1, flushOptions: $options);
            self::fail('Expected the bulk operation to fail.');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame($outer ? 1 : 0, $tx->getLevel());
        if ($outer) {
            $tx->rollBack();
        }
        $this->work->flush();
        self::assertSame(['old'], $this->storedNames());
    }

    public function testFailedBulkCommitKeepsOnlyTheWorkFromTheEarlierCommit(): void
    {
        $this->db->update('PRAGMA foreign_keys = ON');
        $this->db->update('CREATE TABLE links (user_id INTEGER REFERENCES archetype_e2e_users(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->work->add($this->newUser(2));
        $earlier = $this->newUser(3);
        $this->db->getTransactionManager()->addAfterCommitCallback(fn() => $this->work->add($earlier));
        try {
            $this->work->persistAll([$this->newUser(1)], function () use ($earlier): void {
                $this->work->remove($earlier);
                $this->work->add($this->newUser(4));
                $this->db->insert('INSERT INTO links VALUES (99)');
            }, bulkThreshold: 1);
            self::fail('The deferred constraint must fail at commit.');
        } catch (\PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame(['old', 'user2', 'user3'], $this->storedNames());
    }

    /** @dataProvider commitCallbacks */
    public function testBulkKeepsQueuedWorkWhenTheDatabaseHasCommitted(bool $fail): void
    {
        if ($fail) {
            $this->db->getTransactionManager()->addAfterCommitCallback(static fn() => throw new \RuntimeException('listener failed'));
        }
        try {
            $this->work->persistAll([$this->newUser(2)], function (array $items): void {
                $this->mapper->insertGraph($items[0]);
                $this->work->add($this->newUser(3));
            }, bulkThreshold: 1);
            self::assertFalse($fail);
        } catch (AfterCommitException $e) {
            self::assertTrue($fail);
        }
        self::assertSame(['old', 'user2'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame(['old', 'user2', 'user3'], $this->storedNames());
    }

    public function testBulkCannotFlushOrStartAnotherWriteInsideTheCallback(): void
    {
        $nested = 0;
        $this->work->persistAll([$this->newUser(2)], function (array $items) use (&$nested): void {
            $this->mapper->insertGraph($items[0]);
            $this->work->add($this->newUser(3));
            foreach ([
                fn() => $this->work->flush(),
                fn() => $this->work->transactional(static fn() => self::fail('Nested transaction started.')),
                fn() => $this->work->removeAll([$items[0]]),
                fn() => $this->work->persistAll([$items[0]], static fn() => null, bulkThreshold: 1),
            ] as $call) {
                try {
                    $call();
                } catch (\LogicException $e) {
                    self::assertStringContainsString('flush is in progress', $e->getMessage());
                    ++$nested;
                }
            }
        }, bulkThreshold: 1);
        self::assertSame(4, $nested);
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame(['old', 'user2', 'user3'], $this->storedNames());
    }

    /** @dataProvider writeModes */
    public function testBulkCannotPublishSnapshotsAfterReplacingItsTransaction(FlushOptions $options): void
    {
        $tx = $this->db->getTransactionManager();
        $user = $this->mapper->getUser(1);
        if ($options->transactionScope() !== FlushOptions::TRANSACTION_PER_FLUSH) {
            $tx->beginTransaction();
        }
        $user->name = 'edited';
        try {
            $this->work->persistAll([$user], function () use ($tx): void {
                $this->db->update("UPDATE archetype_e2e_users SET name = 'edited'");
                $tx->rollBack();
                $tx->beginTransaction();
            }, bulkThreshold: 1, flushOptions: $options);
            self::fail('The bulk write completed in another transaction.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame(['old'], $this->storedNames());
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
        self::assertTrue($tx->rollBack());
    }

    public function testInterruptedWriteCannotPublishOrContinueInAReplacementTransaction(): void
    {
        $tx = $this->db->getTransactionManager();
        $this->work->add($this->newUser(2));
        $this->work->add($this->newUser(3));
        $this->db->setLogger(function (string $kind) use ($tx): void {
            if ($kind === 'insert') {
                $this->db->setLogger(null);
                $tx->rollBack();
                $tx->beginTransaction();
            }
        });
        try {
            $this->work->flush();
            self::fail('The batch crossed transaction boundaries.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame(['old'], $this->storedNames());
        self::assertSame([], $this->registry->getIdentityMap()->getAll());
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '2'));
        self::assertSame(2, $this->work->pendingCount());
        self::assertTrue($tx->rollBack());
        $this->work->flush();
        self::assertSame(['old', 'user2', 'user3'], $this->storedNames());
    }

    public function testEmptyFlushLeavesCommitCallbackForTheNextWrite(): void
    {
        $user = $this->mapper->getUser(1);
        $commits = 0;
        $this->db->getTransactionManager()->addAfterCommitCallback(static function () use (&$commits): void {
            ++$commits;
        });

        $this->work->flush();
        self::assertSame(0, $commits);

        $user->name = 'new';
        $this->work->flush();
        self::assertSame(1, $commits);
        self::assertSame([['name' => 'new']], $this->db->select('SELECT name FROM archetype_e2e_users'));
    }

    public function testAfterCommitFailureReportsErrorWithoutRepeatingTheUpdate(): void
    {
        $this->db->update('CREATE TABLE audit (name TEXT)');
        $this->db->update('CREATE TRIGGER updated AFTER UPDATE ON archetype_e2e_users
            BEGIN INSERT INTO audit VALUES (NEW.name); END');
        $this->mapper->getUser(1)->name = 'new';
        $tx = $this->db->getTransactionManager();
        $failure = new \RuntimeException('callback failed', 40001);
        $tx->addAfterCommitCallback(static fn() => throw $failure);
        try {
            $this->work->flush();
            self::fail('Expected an after-commit failure.');
        } catch (AfterCommitException $e) {
            self::assertSame($failure, $e->getPrevious());
        }

        self::assertSame(0, $tx->getLevel());
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(0, $this->work->retryStats()['totalRetries']);
        $this->work->flush();
        self::assertSame([['name' => 'new']], $this->db->select('SELECT name FROM audit'));
    }

    public function testCommitFailureRestoresTheBatchForTheNextFlush(): void
    {
        $this->db->update('PRAGMA foreign_keys = ON');
        $this->db->update('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
        $this->db->update('CREATE TABLE children (parent_id INTEGER REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->update('CREATE TRIGGER check_parent AFTER INSERT ON archetype_e2e_users
            BEGIN INSERT INTO children VALUES (NEW.id); END');
        $this->work->add($this->newUser(2));
        try {
            $this->work->flush();
            self::fail('Expected a deferred constraint violation at commit.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }

        self::assertSame(0, $this->db->getTransactionManager()->getLevel());
        self::assertSame(1, $this->work->pendingCount());
        self::assertSame(['old'], $this->storedNames());
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '2'));
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '2'));
        $this->db->insert('INSERT INTO parents VALUES (2)');
        $this->work->flush();
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(['old', 'user2'], $this->storedNames());
    }

    public static function commitCallbacks(): iterable
    {
        yield 'success' => [false];
        yield 'later callback failed' => [true];
    }

    /** @dataProvider commitCallbacks */
    public function testAfterCommitWorkSurvivesForTheNextFlush(bool $fail): void
    {
        $tx = $this->db->getTransactionManager();
        $this->work->add($this->newUser(2));
        $tx->addAfterCommitCallback(function (): void {
            $this->work->add($this->newUser(3));
        });
        if ($fail) {
            $tx->addAfterCommitCallback(static fn() => throw new \RuntimeException('callback failed'));
        }
        try {
            $this->work->flush();
            self::assertFalse($fail);
        } catch (AfterCommitException $error) {
            self::assertTrue($fail);
            self::assertSame('callback failed', $error->getPrevious()->getMessage());
        }
        self::assertSame(['old', 'user2'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame(['old', 'user2', 'user3'], $this->storedNames());
    }

    public function testCallingFlushFromAListenerCannotRunTheBatchTwice(): void
    {
        $events = new EventManager();
        $calls = 0;
        $events->addEventListener(Events::PRE_INSERT, function () use (&$calls): void {
            if (++$calls === 1) {
                $this->work->flush();
            }
        });
        $this->work->setEventManager($events);
        $this->work->add($this->newUser(2));
        try {
            $this->work->flush();
            self::fail('Re-entry must stop before the first write.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('flush', $error->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertSame(['old'], $this->storedNames());
        $this->work->flush();
        self::assertSame(2, $calls);
        self::assertSame(['old', 'user2'], $this->storedNames());
    }

    public function testCancelledTransactionRestoresOnlyThePreexistingQueueAndFieldMask(): void
    {
        $user = $this->mapper->getUser(1);
        $user->name = 'accepted';
        $user->email = 'cancelled@example.test';
        $this->work->markDirty($user, ['name']);
        try {
            $this->work->transactional(function (UnitOfWork $work) use ($user): void {
                $work->markDirty($user, ['email']);
                $work->add($this->newUser(2));
                throw new \LogicException('cancel');
            });
            self::fail('Expected cancellation.');
        } catch (\LogicException $e) {
            self::assertSame('cancel', $e->getMessage());
        }

        self::assertSame(1, $this->work->pendingCount());
        $this->work->transactional(fn(UnitOfWork $work) => $work->add($this->newUser(3)));
        self::assertSame([1, 3], array_column($this->db->select('SELECT id FROM archetype_e2e_users ORDER BY id'), 'id'));
        self::assertSame([['name' => 'accepted', 'email' => 'old@example.test']],
            $this->db->select('SELECT name, email FROM archetype_e2e_users WHERE id = 1'));
    }

    public static function closedScopes(): iterable
    {
        yield 'outermost callback returns' => [false, false];
        yield 'outermost callback throws' => [false, true];
        yield 'inner callback returns' => [true, false];
        yield 'inner callback throws' => [true, true];
    }

    /** @dataProvider closedScopes */
    public function testAnEndedScopeCannotFlushOrFinishTheCallersTransaction(bool $nested, bool $throw): void
    {
        $tx = $this->db->getTransactionManager();
        if ($nested) {
            $tx->beginTransaction();
            $this->db->update("UPDATE archetype_e2e_users SET name = 'outer'");
        }
        try {
            $this->work->transactional(function (UnitOfWork $work) use ($tx, $throw): void {
                $work->add($this->newUser(2));
                $tx->rollBack();
                if ($throw) {
                    throw new \LogicException('cancel');
                }
            });
            self::fail('The callback closed its own scope.');
        } catch (\LogicException $error) {
            self::assertStringContainsString($throw ? 'cancel' : 'transaction level', $error->getMessage());
        }
        self::assertSame((int)$nested, $tx->getLevel());
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame([$nested ? 'outer' : 'old'], $this->storedNames());
        if ($nested) {
            $tx->rollBack();
            self::assertSame(['old'], $this->storedNames());
        }
    }

    /** @dataProvider closedScopes */
    public function testTransactionalLeavesAReplacementAtTheSameLevelUntouched(bool $nested, bool $throw): void
    {
        $tx = $this->db->getTransactionManager();
        if ($nested) {
            $tx->beginTransaction();
        }
        try {
            $this->work->transactional(function (UnitOfWork $work) use ($tx, $throw): void {
                $work->add($this->newUser(2));
                $tx->rollBack();
                $tx->beginTransaction();
                $this->db->update("UPDATE archetype_e2e_users SET name = 'replacement'");
                if ($throw) {
                    throw new \LogicException('cancel');
                }
            });
            self::fail('The replacement was committed.');
        } catch (\LogicException $error) {
            self::assertStringContainsString($throw ? 'cancel' : 'transaction level', $error->getMessage());
        }
        self::assertSame((int)$nested + 1, $tx->getLevel());
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(['replacement'], $this->storedNames());
        $tx->rollBack();
        self::assertSame(['old'], $this->storedNames());
        if ($nested) {
            $tx->rollBack();
        }
    }

    public function testRollbackStopsIfASavepointHookReplacesItsParent(): void
    {
        $tx = $this->db->getTransactionManager();
        try {
            $this->work->transactional(function () use ($tx): void {
                $tx->beginTransaction();
                $tx->addAfterRollbackCallback(function () use ($tx): void {
                    $tx->rollBack();
                    $tx->beginTransaction();
                    $this->db->update("UPDATE archetype_e2e_users SET name = 'replacement'");
                });
                throw new \LogicException('cancel');
            });
            self::fail('Expected cancellation.');
        } catch (\LogicException $error) {
            self::assertSame('cancel', $error->getMessage());
        }
        self::assertSame(1, $tx->getLevel());
        self::assertSame(['replacement'], $this->storedNames());
        $tx->rollBack();
    }

    public function testUnbalancedSavepointIsUnwoundToTheCallersLevel(): void
    {
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->db->update("UPDATE archetype_e2e_users SET name = 'outer'");
        try {
            $this->work->transactional(function () use ($tx): void {
                $this->db->update("UPDATE archetype_e2e_users SET name = 'inner'");
                $tx->beginTransaction();
                $this->db->update("UPDATE archetype_e2e_users SET name = 'unfinished'");
            });
            self::fail('The callback left a savepoint open.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame(1, $tx->getLevel());
        self::assertSame(['outer'], $this->storedNames());
        $tx->rollBack();
        self::assertSame(['old'], $this->storedNames());
    }

    public function testPreInsertCannotMoveAnAutomaticFlushIntoAReplacementTransaction(): void
    {
        $tx = $this->db->getTransactionManager();
        $events = new EventManager();
        $events->addEventListener(Events::PRE_INSERT, static function () use ($tx): void {
            $tx->commit();
            $tx->beginTransaction();
        });
        $this->work->setEventManager($events);
        try {
            $this->work->transactional(fn(UnitOfWork $work) => $work->add($this->newUser(2)));
            self::fail('The listener replaced the transaction.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame(1, $tx->getLevel());
        self::assertSame(['old'], $this->storedNames());
        $tx->rollBack();
    }

    public function testPreInsertCannotMoveAnAutomaticFlushOutOfItsTransaction(): void
    {
        $events = new EventManager();
        $tx = $this->db->getTransactionManager();
        $events->addEventListener(Events::PRE_INSERT, static fn() => $tx->rollBack());
        $this->work->setEventManager($events);
        try {
            $this->work->transactional(fn(UnitOfWork $work) => $work->add($this->newUser(2)));
            self::fail('A listener closed the transaction.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('transaction level', $error->getMessage());
        }
        self::assertSame(0, $tx->getLevel());
        self::assertSame(['old'], $this->storedNames());
    }

    public function testNestedCancellationAfterFlushRestoresOuterInsertAndDropsRolledBackIdentities(): void
    {
        $this->work->transactional(function (UnitOfWork $outer): void {
            $outer->add($this->newUser(2));
            try {
                $outer->transactional(function (UnitOfWork $inner): void {
                    $inner->add($this->newUser(3));
                    $inner->flush(FlushOptions::joinExisting());
                    throw new \LogicException('cancel savepoint');
                });
                self::fail('Expected cancellation.');
            } catch (\LogicException $e) {
                self::assertSame('cancel savepoint', $e->getMessage());
            }

            self::assertSame(1, $outer->pendingCount());
            self::assertNull($this->registry->getIdentityMap()->get(User::class, '3'));
            self::assertNull($this->registry->getSnapshotMap()->get(User::class, '3'));
        });
        self::assertSame([1, 2], array_column($this->db->select('SELECT id FROM archetype_e2e_users ORDER BY id'), 'id'));
    }

    public function testFirstDirectReadSurvivesRollbackAndIsSavedOnceOnRetry(): void
    {
        $updates = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $args) use (&$updates): void {
            if ($kind === 'update') {
                $updates[] = [$sql, $args];
            }
        });
        $user = $this->mapper->getUser(1);
        $user->name = 'edited';
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->work->flush(FlushOptions::joinExisting());
        self::assertSame(['edited'], $this->storedNames());
        self::assertCount(1, $updates);
        $tx->rollBack();
        self::assertSame(['old'], $this->storedNames());
        self::assertSame($user, $this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);

        $this->work->flush();
        $this->work->flush();
        self::assertCount(2, $updates);
        self::assertSame($updates[0], $updates[1]);
        self::assertSame(['edited'], $this->storedNames());
        self::assertSame($user, $this->registry->getMapper(User::class)->getUser(1));
    }

    public function testRollbackRestoresTheOriginalSnapshotAcrossFlushesAndSavepoints(): void
    {
        $user = $this->mapper->getUser(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $user->name = 'first';
        $this->work->flush(FlushOptions::joinExisting());
        $this->work->markDirty($user);
        self::assertSame(0, $this->work->pendingCount());

        $user->name = 'second';
        $this->work->flush(FlushOptions::perFlush());
        $tx->rollBack();
        self::assertSame('old', $this->db->select('SELECT name FROM archetype_e2e_users')[0]['name']);
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);

        $user->name = 'second';
        $this->work->markDirty($user);
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame('second', $this->db->select('SELECT name FROM archetype_e2e_users')[0]['name']);
    }

    public function testRepeatedWritesRestoreEachMapValueInReverseRegistrationOrder(): void
    {
        $user = $this->mapper->getUser(1);
        $tx = $this->db->getTransactionManager();
        $snapshots = $this->registry->getSnapshotMap();
        $seen = [];
        $tx->beginTransaction();
        $user->name = 'first';
        $this->work->flush(FlushOptions::joinExisting());
        $tx->addAfterRollbackCallback(static function () use ($snapshots, &$seen): void {
            $seen[] = $snapshots->get(User::class, '1')['name'];
        });
        $user->name = 'second';
        $this->work->flush(FlushOptions::perFlush());
        $tx->addAfterRollbackCallback(static function () use ($snapshots, &$seen): void {
            $seen[] = $snapshots->get(User::class, '1')['name'];
        });
        $tx->rollBack();

        self::assertSame(['second', 'first'], $seen);
        self::assertSame('old', $snapshots->get(User::class, '1')['name']);
    }

    public function testClearManagedStatePreventsRollbackFromRestoringDiscardedEntries(): void
    {
        $user = $this->mapper->getUser(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->work->remove($user);
        $this->work->flush();
        $this->work->clearManagedState();
        $tx->rollBack();
        self::assertSame([], $this->registry->getIdentityMap()->getAll());
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '1'));
        self::assertNotSame($user, $this->mapper->getUser(1));
    }

    public function testGraphDeleteEvictsBothMapsAndOuterRollbackRestoresTheOriginalEntries(): void
    {
        $user = $this->mapper->getUser(1);
        $snapshot = $this->registry->getSnapshotMap()->get(User::class, '1');
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->work->remove($user);
        $this->work->flush();
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '1'));

        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (1, 'new@example.test', 'replacement')");
        self::assertNotSame($user, $this->mapper->getUser(1));
        $tx->rollBack();

        self::assertSame($user, $this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertSame($snapshot, $this->registry->getSnapshotMap()->get(User::class, '1'));
        self::assertSame('old', $this->mapper->getUser(1)->name);
    }

    public static function batchActions(): iterable
    {
        yield 'persist managed objects' => ['persistAll'];
        yield 'remove managed objects' => ['removeAll'];
    }

    /** @dataProvider batchActions */
    public function testBatchBoundariesDoNotUpdateLaterItemsInAdvance(string $method): void
    {
        $updates = $method === 'persistAll' ? [1, 2] : [];
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two')");
        $this->db->update('CREATE TABLE updates (id INTEGER)');
        $this->db->update('CREATE TRIGGER audit AFTER UPDATE ON archetype_e2e_users
            BEGIN INSERT INTO updates VALUES (NEW.id); END');
        $first = $this->mapper->getUser(1);
        $second = $this->mapper->getUser(2);
        $first->name = 'Alice';
        $second->name = 'Bob';
        self::assertSame(2, $this->work->{$method}([$first, $second], flushEvery: 1));
        self::assertSame($updates, array_column($this->db->select('SELECT id FROM updates ORDER BY rowid'), 'id'));
        self::assertSame($updates === [] ? [] : ['Alice', 'Bob'], $this->storedNames());
    }

    /** @dataProvider batchActions */
    public function testInvalidManagedBatchLeavesItsIncomingQueueIntact(string $method): void
    {
        $target = $this->mapper->getUser(1);
        $this->work->add($this->newUser(3));
        $target->id = 2;
        try {
            $this->work->{$method}([$target]);
            self::fail('A managed object cannot move to another key.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(1, $this->work->pendingCount());
        $target->id = 1;
        $this->work->flush();
        self::assertSame(['old', 'user3'], $this->storedNames());
    }

    public function testTransactionalRollsBackEarlierBatchesWhenTheLastOneFails(): void
    {
        $this->db->update('CREATE UNIQUE INDEX user_email ON archetype_e2e_users(email)');
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two')");
        $first = $this->mapper->getUser(1);
        $second = $this->mapper->getUser(2);
        $first->name = 'first edit';
        $second->name = 'second edit';
        $second->email = $first->email;
        try {
            $this->work->transactional(
                static fn(UnitOfWork $work) => $work->persistAll([$first, $second], flushEvery: 1)
            );
            self::fail('The second batch should have violated the unique index.');
        } catch (\PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(['old', 'two'], $this->storedNames());
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
        $second->email = 'two@example.test';
        $this->work->flush();
        self::assertSame(['first edit', 'second edit'], $this->storedNames());
    }

    public function testBatchRemovalCancelsAPendingInsertBeforeAnySql(): void
    {
        $new = $this->newUser(2);
        $this->work->add($new);
        $this->db->update("CREATE TRIGGER reject_insert BEFORE INSERT ON archetype_e2e_users
            BEGIN SELECT RAISE(ABORT, 'unexpected insert'); END");
        self::assertSame(2, $this->work->removeAll([$this->newUser(1), $new], flushEvery: 1));
        self::assertSame([], $this->storedNames());
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testRepeatedRemovalCannotTurnACancelledInsertIntoADelete(): void
    {
        $new = $this->newUser(1);
        $this->work->add($new);
        $count = $this->work->removeAll([$new, $new], flushEvery: 1);
        self::assertSame(['old'], $this->storedNames());
        self::assertSame(0, $this->work->pendingCount());
        self::assertSame(1, $count);
    }

    public function testBulkThresholdAndCallbackUseDistinctTargetsInInputOrder(): void
    {
        $first = $this->newUser(1);
        $second = $this->newUser(2);
        $count = $this->work->persistAll(
            [$first, $first],
            static fn() => self::fail('A single target should not reach the bulk threshold.'),
            bulkThreshold: 2
        );
        self::assertSame(1, $count);
        self::assertSame(['user1'], $this->storedNames());
        $count = $this->work->persistAll(
            [$second, $first, $second],
            function (array $items) use ($second, $first): void {
                self::assertSame([$second, $first], $items);
                $this->mapper->insertGraph($items[0]);
                $this->mapper->updateGraph($items[1]);
            },
            bulkThreshold: 2
        );
        self::assertSame(2, $count);
        self::assertSame(['user1', 'user2'], $this->storedNames());
    }

    public function testBatchCoalescesAPreviouslyQueuedUpdate(): void
    {
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two')");
        $this->db->update('CREATE TABLE updates (id INTEGER)');
        $this->db->update('CREATE TRIGGER audit AFTER UPDATE ON archetype_e2e_users
            BEGIN INSERT INTO updates VALUES (NEW.id); END');
        $second = $this->newUser(2);
        $this->work->markDirty($second, ['name']);
        $this->work->persistAll([$this->newUser(1), $second], flushEvery: 1);
        self::assertSame([1, 2], array_column($this->db->select('SELECT id FROM updates ORDER BY id'), 'id'));
        self::assertSame('user2@example.test', $this->db->select('SELECT email FROM archetype_e2e_users WHERE id = 2')[0]['email']);
    }

    public function testLastBatchDoesNotFlushWorkAddedByItsCommitCallback(): void
    {
        $this->db->getTransactionManager()->addAfterCommitCallback(fn() => $this->work->add($this->newUser(3)));
        $this->work->persistAll([$this->newUser(1)], flushEvery: 1);
        self::assertSame(['user1'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
        $this->work->flush();
        self::assertSame(['user1', 'user3'], $this->storedNames());
    }

    public static function batchRoutes(): iterable
    {
        yield 'regular batches' => [null];
        yield 'bulk operation' => [static fn() => self::fail('Invalid input reached the bulk callback.')];
    }

    /** @dataProvider batchRoutes */
    public function testCannotChangeTheTargetAfterYieldingIt(?callable $bulk): void
    {
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two')");
        $items = (function (): \Generator {
            yield $this->newUser(1);
            $next = $this->newUser(2);
            yield $next;
            $next->id = 3;
        })();
        $this->work->add($this->newUser(4));
        try {
            $this->work->removeAll($items, $bulk, bulkThreshold: 1, flushEvery: 1);
            self::fail('The input changed during iteration.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old', 'two'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
    }

    /** @dataProvider batchRoutes */
    public function testConflictingInstancesFailBeforeTheFirstBatch(?callable $bulk): void
    {
        $this->work->add($this->newUser(3));
        try {
            $this->work->persistAll([$this->newUser(1), $this->newUser(1)], $bulk, bulkThreshold: 1, flushEvery: 1);
            self::fail('The same key cannot belong to two instances.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('different instance', $error->getMessage());
        }
        self::assertSame(['old'], $this->storedNames());
        self::assertSame(1, $this->work->pendingCount());
    }

    public function testBulkRejectsConflictingAssignedIdsBeforePublishingSnapshots(): void
    {
        $existing = $this->mapper->getUser(1);
        $snapshot = $this->registry->getSnapshotMap()->get(User::class, '1');
        try {
            $this->work->persistAll([$this->newUser(0), $existing], function (array $items): void {
                $this->db->update("UPDATE archetype_e2e_users SET name = 'conflict' WHERE id = 1");
                $items[0]->id = 1;
            }, bulkThreshold: 1);
            self::fail('Bulk operation published conflicting IDs.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('different instance', $error->getMessage());
        }
        self::assertSame(['old'], $this->storedNames());
        self::assertSame($existing, $this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertSame($snapshot, $this->registry->getSnapshotMap()->get(User::class, '1'));
    }

    public function testBulkCanAssignDistinctIdsToNewObjects(): void
    {
        $this->work->persistAll([$this->newUser(0), $this->newUser(0)], function (array $items): void {
            foreach ($items as $i => $item) {
                $item->id = $i + 2;
                $item->name = 'row' . $item->id;
                $this->mapper->insertGraph($item);
            }
        }, bulkThreshold: 1);
        self::assertSame(['old', 'row2', 'row3'], $this->storedNames());
        self::assertSame('row2', $this->registry->getSnapshotMap()->get(User::class, '2')['name']);
        self::assertSame('row3', $this->registry->getSnapshotMap()->get(User::class, '3')['name']);
    }

    /** @dataProvider batchActions */
    public function testAnEarlierBatchCannotRetargetItsNextItem(string $method): void
    {
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two'), (3, 'three@example.test', 'three')");
        $later = $this->newUser(2);
        $this->db->setLogger(function () use ($later): void {
            $this->db->setLogger(null);
            $later->id = 3;
        });
        try {
            $this->work->{$method}([$this->newUser(1), $later], flushEvery: 1);
            self::fail('An earlier SQL operation redirected the second batch.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame($method === 'persistAll' ? ['user1', 'two', 'three'] : ['two', 'three'], $this->storedNames());
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testDrainingTheQueueCannotRedirectABulkDelete(): void
    {
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two')");
        $target = $this->newUser(1);
        $this->work->add($this->newUser(3));
        $this->db->getTransactionManager()->addAfterCommitCallback(static function () use ($target): void {
            $target->id = 2;
        });
        try {
            $this->work->removeAll([$target], $this->deleteUsers(...), bulkThreshold: 1);
            self::fail('A different row was deleted by the bulk callback.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old', 'two', 'user3'], $this->storedNames());
    }

    /** @dataProvider batchActions */
    public function testBulkCannotPublishStateUnderAnotherObjectsKey(string $method): void
    {
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (2, 'two@example.test', 'two')");
        $user = $this->mapper->getUser(1);
        $other = $this->mapper->getUser(2);
        try {
            $this->work->{$method}([$user], function (array $items) use ($method): void {
                if ($method === 'removeAll') {
                    $this->db->delete('DELETE FROM archetype_e2e_users WHERE id = 1');
                } else {
                    $this->db->update("UPDATE archetype_e2e_users SET name = 'changed' WHERE id = 1");
                }
                $items[0]->id = 2;
            }, bulkThreshold: 1);
            self::fail('A changed ID redirected the bulk result to another managed object.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(['old', 'two'], $this->storedNames());
        self::assertSame($other, $this->registry->getIdentityMap()->get(User::class, '2'));
        self::assertSame('two', $this->registry->getSnapshotMap()->get(User::class, '2')['name']);
    }

    public function testCompositeBulkReadBelongsToTheActualConnectionSavepoint(): void
    {
        $other = new PdoClient(new SqliteAccess([]));
        $tx = $this->db->getTransactionManager();
        $coordinator = new CompositeTransactionManager('both', [$tx, $other->getTransactionManager()]);
        $work = new UnitOfWork($this->registry, $coordinator);
        $work->persistAll([$this->newUser(2)], function (array $items) use ($tx): void {
            $tx->beginTransaction();
            $this->db->update("UPDATE archetype_e2e_users SET name = 'temporary' WHERE id = 1");
            self::assertSame('temporary', $this->mapper->getUser(1)->name);
            $tx->rollBack();
            $this->mapper->insertGraph($items[0]);
        }, bulkThreshold: 1);

        self::assertSame(['old', 'user2'], $this->storedNames());
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '1'));
        self::assertSame('old', $this->mapper->getUser(1)->name);
        self::assertSame(0, $tx->getLevel());
        self::assertSame(0, $other->getTransactionManager()->getLevel());
    }

    public function testCompositeBulkRollbackDoesNotRecreateTheParticipantSnapshot(): void
    {
        $other = new PdoClient(new SqliteAccess([]));
        $tx = $this->db->getTransactionManager();
        $coordinator = new CompositeTransactionManager('both', [$tx, $other->getTransactionManager()]);
        $work = new UnitOfWork($this->registry, $coordinator);
        $coordinator->beginTransaction();
        $work->persistAll([$this->newUser(2)], function (array $items): void {
            $this->mapper->insertGraph($items[0]);
        }, bulkThreshold: 1);
        self::assertNotNull($this->registry->getSnapshotMap()->get(User::class, '2'));
        self::assertTrue($coordinator->rollBack());
        self::assertSame(['old'], $this->storedNames());
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '2'));
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '2'));
    }

    public function testCompositeBulkRollbackRestoresAnEntityDeletedByAParticipant(): void
    {
        $other = new PdoClient(new SqliteAccess([]));
        $tx = $this->db->getTransactionManager();
        $coordinator = new CompositeTransactionManager('both', [$tx, $other->getTransactionManager()]);
        $work = new UnitOfWork($this->registry, $coordinator);
        $original = $this->mapper->getUser(1);
        $coordinator->beginTransaction();
        $work->removeAll([$original], function (array $items): void {
            $this->mapper->deleteGraph($items[0]);
        }, bulkThreshold: 1);
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertTrue($coordinator->rollBack());
        self::assertSame(['old'], $this->storedNames());
        self::assertSame($original, $this->registry->getIdentityMap()->get(User::class, '1'));
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
    }

    public function testBulkPreservesTheFieldMaskWrittenByAGraph(): void
    {
        $user = $this->mapper->getUser(1);
        $user->name = 'stored';
        $user->email = 'pending@example.test';
        $this->work->persistAll([$user], function (array $items): void {
            $this->mapper->updateGraph($items[0], ['name' => true]);
        }, bulkThreshold: 1);
        $read = 'SELECT email FROM archetype_e2e_users WHERE id = 1';
        self::assertSame('old@example.test', $this->db->select($read)[0]['email']);
        self::assertSame('old@example.test', $this->registry->getSnapshotMap()->get(User::class, '1')['email']);
        $this->work->flush();
        self::assertSame('pending@example.test', $this->db->select($read)[0]['email']);
    }

    /** @dataProvider writeModes */
    public function testBulkDoesNotResnapshotAnUnchangedWriteAfterALaterEdit(FlushOptions $options): void
    {
        $user = $this->mapper->getUser(1);
        $this->work->persistAll([$user], function (array $items): void {
            $this->mapper->updateGraph($items[0]);
            $items[0]->name = 'pending';
        }, bulkThreshold: 1, flushOptions: $options);
        self::assertSame(['old'], $this->storedNames());
        self::assertSame('old', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
        $this->work->flush();
        self::assertSame(['pending'], $this->storedNames());
    }

    public function testBulkUsesTheRawWriteAfterRollingBackAGraphSavepoint(): void
    {
        $user = $this->mapper->getUser(1);
        $tx = $this->db->getTransactionManager();
        $this->work->persistAll([$user], function (array $items) use ($tx): void {
            $tx->beginTransaction();
            $items[0]->name = 'discarded';
            $this->mapper->updateGraph($items[0]);
            $tx->rollBack();
            $items[0]->name = 'raw';
            $this->db->update("UPDATE archetype_e2e_users SET name = 'raw' WHERE id = 1");
        }, bulkThreshold: 1);
        self::assertSame(['raw'], $this->storedNames());
        self::assertSame('raw', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
        $this->work->markDirty($user);
        self::assertSame(0, $this->work->pendingCount());
    }

    public function testBulkRetainsTheOuterGraphSnapshotAfterAnInnerRollback(): void
    {
        $user = $this->mapper->getUser(1);
        $tx = $this->db->getTransactionManager();
        $this->work->persistAll([$user], function (array $items) use ($tx): void {
            $items[0]->name = 'outer';
            $this->mapper->updateGraph($items[0]);
            $tx->beginTransaction();
            $items[0]->name = 'pending';
            $this->mapper->updateGraph($items[0]);
            $tx->rollBack();
        }, bulkThreshold: 1);
        self::assertSame(['outer'], $this->storedNames());
        self::assertSame('outer', $this->registry->getSnapshotMap()->get(User::class, '1')['name']);
        $this->work->flush();
        self::assertSame(['pending'], $this->storedNames());
    }

    public function testBulkOperationCanUseABalancedSavepoint(): void
    {
        $user = $this->mapper->getUser(1);
        $user->name = 'edited';
        $tx = $this->db->getTransactionManager();
        $this->work->persistAll([$user], function (array $items) use ($tx): void {
            $tx->beginTransaction();
            $this->mapper->updateGraph($items[0]);
            $tx->commit();
        }, bulkThreshold: 1);
        self::assertSame(['edited'], $this->storedNames());
        self::assertSame(0, $tx->getLevel());
    }

    public function testBulkDoesNotWriteManagedItemsWhileDrainingAnEarlierQueue(): void
    {
        $user = $this->mapper->getUser(1);
        $user->name = 'edited';
        $this->work->add($this->newUser(2));
        $this->work->persistAll([$user], function (): void {
            self::assertSame(['old', 'user2'], $this->storedNames());
            $this->db->update("UPDATE archetype_e2e_users SET name = 'edited' WHERE id = 1");
        }, bulkThreshold: 1);
        self::assertSame(['edited', 'user2'], $this->storedNames());
    }

    public function testBulkDeleteEvictsIdentityAndSnapshotBeforeIdReuse(): void
    {
        $user = $this->mapper->getUser(1);
        $this->work->removeAll([$user], $this->deleteUsers(...), bulkThreshold: 1);
        self::assertNull($this->registry->getSnapshotMap()->get(User::class, '1'));
        $this->db->insert("INSERT INTO archetype_e2e_users VALUES (1, 'new@example.test', 'replacement')");
        $replacement = $this->mapper->getUser(1);
        self::assertNotSame($user, $replacement);
        self::assertSame('replacement', $replacement->name);
    }

    public function testDirectGraphDeletionRestoresIdentityAndSnapshotOnRollback(): void
    {
        $user = $this->mapper->getUser(1);
        $snapshot = $this->registry->getSnapshotMap()->get(User::class, '1');
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->mapper->deleteGraph($user);
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '1'));
        $tx->rollBack();
        self::assertSame($user, $this->mapper->getUser(1));
        self::assertSame($snapshot, $this->registry->getSnapshotMap()->get(User::class, '1'));
    }

    public function testOuterRollbackRestoresBulkDeletedIdentityAndSnapshot(): void
    {
        $user = $this->mapper->getUser(1);
        $tx = $this->db->getTransactionManager();
        $tx->beginTransaction();
        $this->work->removeAll([$user], $this->deleteUsers(...), bulkThreshold: 1, flushOptions: FlushOptions::joinExisting());
        self::assertNull($this->registry->getIdentityMap()->get(User::class, '1'));
        $tx->rollBack();
        self::assertSame($user, $this->mapper->getUser(1));
        $this->work->markDirty($user);
        self::assertSame(0, $this->work->pendingCount());
    }

    /** @param list<User> $users */
    private function deleteUsers(array $users): void
    {
        $this->db->delete('DELETE FROM archetype_e2e_users WHERE id = :id', ['id' => $users[0]->id]);
    }

    private function newUser(int $id): User
    {
        $user = new User();
        $user->id = $id;
        $user->name = 'user' . $id;
        $user->email = $user->name . '@example.test';
        return $user;
    }
}
