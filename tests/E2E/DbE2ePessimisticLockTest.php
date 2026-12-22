<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\PessimisticLock\PessimisticLockMapper;
use Archetype\E2E\PessimisticLock\PessimisticLockRegistry;
use Archetype\E2E\PessimisticLock\User;
use Archetype\E2E\PessimisticLock\UserCriteria;
use Archetype\E2E\PessimisticLock\UserPage;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Sql\SqlDialect;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ServerDatabase;

abstract class Review
{
    public int $id;
    public string $name;
    public string $kind;
}

final class RatedReview extends Review
{
    public int $score;
}

final readonly class ReviewScore
{
    public function __construct(private string $value) {}
}

interface ReviewRepository
{
    public function read(int $id): Review;
    public function lockForEdit(int $id): Review;
    public function lockedIds(): iterable;
    public function lockedReviews(): iterable;
    public function setScore(int $id, ReviewScore $score): void;
}

final class LockRecord
{
    public int $id;
    public string $name;
    public string $status;
}

interface LockRecordReader
{
    public function read(int $id): LockRecord;
}

interface LockRecordWriter extends LockRecordReader
{
    public function hold(int $id): LockRecord;
    public function save(LockRecord $record): void;
}

final class DbE2ePessimisticLockTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_lock_users';

    private ClientRegistry $first;
    private ClientRegistry $second;
    private PessimisticLockMapper $owner;
    private PessimisticLockMapper $contender;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $mapping = (new MappingCompiler())->compileFile($root . '/tests/fixtures/xml/e2e/e2e-pessimistic-lock.xml');
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    public static function engines(): iterable
    {
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL or MariaDB' => ['mysql'];
    }

    private function connect(string $driver): void
    {
        $this->first = ServerDatabase::registry($driver);
        $this->second = ServerDatabase::registry($driver);
        $this->owner = PessimisticLockRegistry::create($this->first, new SessionContext());
        $this->contender = PessimisticLockRegistry::create($this->second, new SessionContext());
        $a = $this->first->get('default');
        $b = $this->second->get('default');
        $sessionId = $driver === 'pgsql' ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()';
        self::assertNotSame($a->select($sessionId), $b->select($sessionId));
        // Bound the wait even if a regression drops NOWAIT or SKIP LOCKED.
        $b->update($driver === 'pgsql' ? "SET lock_timeout = '1s'" : 'SET SESSION innodb_lock_wait_timeout = 1');
        $a->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $a->update('CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL, status VARCHAR(32))'
            . ($driver === 'mysql' ? ' ENGINE=InnoDB' : ''));
        $a->update("INSERT INTO " . self::TABLE . " (id, name, status) VALUES (1, 'u1', 'active'), (2, 'u2', 'inactive')");
    }

    protected function tearDown(): void
    {
        try {
            if (!isset($this->first, $this->second)) {
                return;
            }
            foreach ([$this->second, $this->first] as $clients) {
                $tx = $clients->get('default')->getTransactionManager();
                if ($tx->getLevel() > 0) {
                    $tx->rollBack();
                }
            }
            $this->first->get('default')->update('DROP TABLE IF EXISTS ' . self::TABLE);
        } finally {
            unset($this->owner, $this->contender, $this->first, $this->second);
        }
    }

    private function reviewMapper(): ReviewMapper
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\E2E" classPrefix="Review" interface="Test\E2E\ReviewRepository">
              <propertyMap id="Score" type="Test\E2E\ReviewScore" access="reflection">
                <property name="value" cast="strict:int"/>
              </propertyMap>
              <resultMap id="Base" type="Test\E2E\Review">
                <id property="id" column="id" cast="strict:int"/>
                <result property="name" column="name"/>
                <result property="kind" column="kind" cast="string"/>
                <discriminator column="kind"><case value="1" resultMap="Rated"/></discriminator>
              </resultMap>
              <resultMap id="Rated" type="Test\E2E\RatedReview">
                <id property="id" column="id" cast="strict:int"/>
                <result property="name" column="name"/>
                <result property="kind" column="kind" cast="string"/>
                <result property="score" column="score" cast="strict:int"/>
              </resultMap>
              <select id="read" resultMap="Base">
                SELECT id, name, 1 AS kind, status AS score FROM archetype_e2e_lock_users WHERE id = #{id}
              </select>
              <select id="lockForEdit" resultMap="Base" lock="update">
                SELECT id, name, '1' AS kind, status AS score FROM archetype_e2e_lock_users WHERE id = #{id}
              </select>
              <select id="lockedIds" resultType="int" stream="true" lock="update">
                SELECT id FROM archetype_e2e_lock_users ORDER BY id
              </select>
              <select id="lockedReviews" resultMap="Base" stream="true" noIdentity="true" lock="share">
                SELECT id, name, 1 AS kind, 10 AS score FROM archetype_e2e_lock_users ORDER BY id
              </select>
              <update id="setScore">
                UPDATE archetype_e2e_lock_users SET status = #{score.value} WHERE id = #{id}
              </update>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        return ReviewRegistry::create($this->first, new SessionContext());
    }

    public static function lockCursors(): iterable
    {
        foreach (self::engines() as $name => [$driver]) {
            yield "{$name} scalar" => [$driver, 'lockedIds'];
            yield "{$name} detached" => [$driver, 'lockedReviews'];
        }
    }

    /** @dataProvider lockCursors */
    public function testReleasedSavepointCannotBeReplacedUnderALockingCursor(string $driver, string $method): void
    {
        $this->connect($driver);
        $mapper = $this->reviewMapper();
        $tx = $this->first->get('default')->getTransactionManager();
        $tx->beginTransaction();
        try {
            $tx->beginTransaction();
            $rows = $mapper->{$method}();
            $first = $rows->current();
            self::assertSame(1, $first instanceof Review ? $first->id : $first);
            $tx->commit();
            $tx->beginTransaction();
            try {
                $rows->next();
                self::fail('The original savepoint no longer exists.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('transaction level changed', $error->getMessage());
            }
            self::assertSame(2, $tx->getLevel());
        } finally {
            while ($tx->getLevel() > 0) {
                $tx->rollBack();
            }
        }
    }

    /** @dataProvider engines */
    public function testOutOfRangePropertyCannotOverwriteALockedRow(string $driver): void
    {
        $this->connect($driver);
        $mapper = $this->reviewMapper();
        $mapper->setScore(1, new ReviewScore((string)PHP_INT_MIN));
        $db = $this->first->get('default');
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        try {
            self::assertSame(PHP_INT_MIN, $mapper->lockForEdit(1)->score);
            $mapper->setScore(1, new ReviewScore(substr((string)PHP_INT_MIN, 1)));
            self::fail('An overflowing integer must fail before binding.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Strict int cast failed', $error->getMessage());
            $row = $db->select('SELECT status FROM ' . self::TABLE . ' WHERE id = 1')[0];
            self::assertSame((string)PHP_INT_MIN, $row['status']);
        } finally {
            $tx->rollBack();
        }
    }

    /** @dataProvider engines */
    public function testFailedLockedConversionDoesNotLeakIntoTheNextRead(string $driver): void
    {
        $this->connect($driver);
        $mapper = $this->reviewMapper();
        $mapper->setScore(1, new ReviewScore('10'));
        $db = $this->first->get('default');
        $entry = $mapper->read(1);
        self::assertInstanceOf(RatedReview::class, $entry);
        $tx = $db->getTransactionManager();
        $tx->beginTransaction();
        try {
            self::assertSame($entry, $mapper->lockForEdit(1));
            $db->update("UPDATE " . self::TABLE . " SET name = 'pending', status = '9223372036854775808' WHERE id = 1");
            $mapper->lockForEdit(1);
            self::fail('The score cannot fit in a PHP integer.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Strict int cast failed', $error->getMessage());
        } finally {
            $tx->rollBack();
        }
        self::assertSame(['u1', 10], [$entry->name, $entry->score]);
        $current = $mapper->read(1);
        self::assertInstanceOf(RatedReview::class, $current);
        self::assertSame(['u1', 10], [$current->name, $current->score]);
    }

    /** @dataProvider engines */
    public function testExclusiveLockAndCommit(string $driver): void
    {
        $this->connect($driver);
        $this->first->withTransaction(['default'], function () use ($driver): void {
            self::assertSame('u1', $this->owner->getUser(1)[0]['name']);
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
            $this->assertConflict($driver, fn() => $this->contender->shareNowait(1));
            $this->second->withTransaction(['default'], function (): void {
                self::assertSame([], $this->contender->nextAvailable(1));
                self::assertSame(2, (int)$this->contender->nextAvailable(null)[0]['id']);
                self::assertSame(2, (int)$this->contender->shareAvailable()[0]['id']);
            });
        });
        $this->assertReleased();
    }

    /** @dataProvider engines */
    public function testSharedLockAndRollback(string $driver): void
    {
        $this->connect($driver);
        $tx = $this->first->get('default')->getTransactionManager();
        self::assertTrue($tx->beginTransaction());
        self::assertSame(1, (int)$this->owner->share(1)[0]['id']);
        $rows = $this->second->withTransaction(['default'], fn() => $this->contender->shareNowait(1));
        self::assertSame(1, (int)$rows[0]['id']);
        $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
        self::assertTrue($tx->rollBack());
        $this->assertReleased();
    }

    /** @dataProvider engines */
    public function testFilteredReadBlocksConcurrentWrite(string $driver): void
    {
        $this->connect($driver);
        $this->first->withTransaction(['default'], function () use ($driver): void {
            self::assertSame(1, (int)$this->owner->getActive(1)[0]['id']);
            $this->assertConflict($driver, fn() => $this->second->get('default')->update(
                "UPDATE " . self::TABLE . " SET name = 'concurrent' WHERE id = 1"
            ));
            self::assertSame([], $this->owner->getActive(2));
        });
        self::assertSame('u1', $this->contender->find(1)->name);
    }

    /** @dataProvider engines */
    public function testFixedDialectKeepsLockingPaginationAndActiveBindings(string $driver): void
    {
        $this->connect($driver);
        $target = $driver === 'pgsql' ? SqlDialect::PgSql
            : ($this->first->get('default')->providerCapabilities()->dialect === SqlDialect::MariaDb ? SqlDialect::MariaDb : SqlDialect::MySql);
        $root = dirname(__DIR__, 2);
        $prefix = 'Fixed' . $target->name;
        $xml = str_replace(
            'classPrefix="PessimisticLock"',
            'classPrefix="' . $prefix . '"',
            file_get_contents($root . '/tests/fixtures/xml/e2e/e2e-pessimistic-lock.xml')
        );
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $target);
        self::assertSame($target === SqlDialect::MariaDb ? 'LOCK IN SHARE MODE' : 'FOR SHARE', $mapping->statement('share')->sql->lock);
        self::assertSame([], $mapping->statement('share')->sql->lockOverrides);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $registry = 'Archetype\\E2E\\PessimisticLock\\' . $prefix . 'Registry';
        $mapper = $registry::create($this->first, new SessionContext());
        $this->first->withTransaction(['default'], function () use ($driver, $mapper): void {
            $scope = $this->createStub(PolicyScopeProvider::class);
            $scope->method('providePolicyScope')->willReturn(new SqlPolicyScope('status = :s', ['s' => 'active']));
            $rows = $mapper->pageForShare($scope, (new UserCriteria())->orderByIdAsc(), (new UserPage())->page(1, 1));
            self::assertSame([1], array_column($rows, 'id'));
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
            $values = $driver === 'pgsql' ? $mapper->getPostgresExpression(1) : $mapper->getMysqlExpression(1);
            self::assertSame(3, (int)$values[0]['num']);
        });
        $this->assertReleased();

        $path = $root . '/var/fixed-' . $target->value . '.xml';
        file_put_contents($path, '<mapper namespace="Test\Fixed"><select id="read" resultType="array" lock="share">'
            . 'SELECT id FROM archetype_e2e_lock_users WHERE id = #{id}</select></mapper>');
        $report = (new DiagnosticsTool())->execute(new DiagnosticsOptions([$path], strict: true, dialect: $target->value));
        self::assertFalse($report->sqlSkipped);
        self::assertSame([], $report->parseErrors);
        self::assertSame([], $report->sqlErrors);
    }

    /** @dataProvider engines */
    public function testDialectOperatorsAreNotCommentsAndCannotHideTheLock(string $driver): void
    {
        $this->connect($driver);
        $read = $driver === 'pgsql' ? $this->owner->getPostgresExpression(...) : $this->owner->getMysqlExpression(...);
        $this->first->withTransaction(['default'], function () use ($read, $driver): void {
            self::assertSame(3, (int)$read(1)[0]['num']);
            self::assertSame([], $read(2));
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
        });
        $this->assertReleased();
    }

    /** @dataProvider engines */
    public function testRequiresTransactionOnTheSelectedConnection(string $driver): void
    {
        $this->connect($driver);
        $this->second->withTransaction(['default'], function (): void {
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('active transaction');
            $this->owner->getUser(1);
        });
    }

    /** @dataProvider engines */
    public function testTransactionEndedOnServerIsRejectedAndConnectionCanBeReused(string $driver): void
    {
        $this->connect($driver);
        $client = $this->first->get('default');
        try {
            $this->first->withTransaction(['default'], function () use ($client): void {
                // Simulate a server-side end of the transaction without touching any application data.
                $client->update('COMMIT');
                self::assertSame(1, $client->getTransactionManager()->getLevel());
                try {
                    $client->update("UPDATE " . self::TABLE . " SET name = 'unintended' WHERE id = 1");
                    self::fail('A write must not escape into autocommit.');
                } catch (\LogicException $error) {
                    self::assertStringContainsString('no longer active', $error->getMessage());
                }
                $this->owner->getUser(1);
            });
            self::fail('A transaction counter alone cannot protect a row.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Unable to confirm rollback', $error->getMessage());
            self::assertInstanceOf(\LogicException::class, $error->getPrevious());
            self::assertStringContainsString('active transaction', $error->getPrevious()->getMessage());
        }
        self::assertSame(0, $client->getTransactionManager()->getLevel());
        $rows = $this->first->withTransaction(['default'], fn() => $this->owner->getUser(1));
        self::assertSame('u1', $rows[0]['name']);
    }

    public function testMysqlDeadlockCannotTurnTheNextWriteIntoAutocommit(): void
    {
        $this->connect('mysql');
        $client = $this->first->get('default');
        $client->update('SET SESSION innodb_lock_wait_timeout = 5');
        // Make the other transaction substantially larger so InnoDB rolls back this one.
        for ($i = 3; $i <= 16; ++$i) {
            $client->insert('INSERT INTO ' . self::TABLE . " (id, name) VALUES (:id, 'extra')", ['id' => $i]);
        }
        $child = <<<'PHP'
require 'vendor/autoload.php';
[$params, $table] = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
$clients = new Archetype\Database\ClientRegistry();
$clients->registerPdoMy('default', $params);
$client = $clients->get('default');
$client->update('SET SESSION innodb_lock_wait_timeout = 5');
$tx = $client->getTransactionManager();
$tx->beginTransaction();
try {
    $client->update("UPDATE {$table} SET name = 'locked' WHERE id > 1");
    echo "ready\n";
    if (fgets(STDIN) === "go\n") {
        $client->update("UPDATE {$table} SET name = 'locked' WHERE id = 1");
    }
} finally {
    $tx->rollBack();
}
PHP;
        $process = proc_open([PHP_BINARY, '-r', $child], [['pipe', 'r'], ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
        self::assertIsResource($process);
        $tx = $client->getTransactionManager();
        $rolledBack = false;
        try {
            stream_set_timeout($pipes[1], 10);
            fwrite($pipes[0], json_encode([ServerDatabase::parameters('mysql'), self::TABLE], JSON_THROW_ON_ERROR) . "\n");
            self::assertSame("ready\n", fgets($pipes[1]));
            $tx->beginTransaction();
            $tx->addAfterRollbackCallback(static function () use (&$rolledBack): void {
                $rolledBack = true;
            });
            $client->update('UPDATE ' . self::TABLE . " SET name = 'first' WHERE id = 1");
            fwrite($pipes[0], "go\n");
            try {
                $client->update('UPDATE ' . self::TABLE . " SET name = 'second' WHERE id = 2");
                self::fail('Expected an InnoDB deadlock.');
            } catch (\PDOException $error) {
                self::assertSame(1213, $error->errorInfo[1]);
            }
            self::assertFalse($tx->isTransactionActive());
            foreach ([
                fn() => $client->update('UPDATE ' . self::TABLE . " SET name = 'leaked' WHERE id = 1"),
                $tx->commit(...),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('A cancelled transaction must reject further operations.');
                } catch (\PDOException $error) {
                    self::assertSame(1213, $error->errorInfo[1]);
                }
            }
            self::assertTrue($tx->rollBack());
        } finally {
            if ($tx->getLevel() > 0) {
                $tx->rollBack();
            }
            fclose($pipes[0]);
            fclose($pipes[1]);
            $status = proc_close($process);
        }
        self::assertSame(0, $status);
        self::assertTrue($rolledBack);
        self::assertSame('u1', $client->select('SELECT name FROM ' . self::TABLE . ' WHERE id = 1')[0]['name']);
    }

    /** @dataProvider engines */
    public function testCrossMapperLockChecksTheKeyAndDiscardsUntrackedRefreshesOnRollback(string $driver): void
    {
        $this->connect($driver);
        $context = new SessionContext();
        $fields = '<id property="id" column="id" cast="int"/><result property="name" column="name"/>';
        $status = '<result property="status" column="status"/>';
        $sql = 'SELECT id,name,status FROM archetype_e2e_lock_users WHERE id=#{id}';
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
            <mapper namespace="Test\E2E" classPrefix="ReadRecord" interface="Test\E2E\LockRecordReader">
              <resultMap id="User" type="Test\E2E\LockRecord">{$status}{$fields}</resultMap>
              <select id="read" resultMap="User">{$sql}</select>
            </mapper>
            XML)));
        GeneratedClasses::load($generator->generate($compiler->compileXml(<<<XML
            <mapper namespace="Test\E2E" classPrefix="WriteRecord" interface="Test\E2E\LockRecordWriter">
              <resultMap id="User" type="Test\E2E\LockRecord" update="save">{$fields}{$status}</resultMap>
              <writeMap id="Writable" type="Test\E2E\LockRecord">
                <field property="id" column="id" write="never"/>
                <field property="name" column="name" write="update"/>
                <field property="status" column="status" write="never"/>
              </writeMap>
              <select id="read" resultMap="User">{$sql}</select>
              <select id="hold" resultMap="User" lock="update">{$sql}</select>
              <update id="save" writeMap="Writable" writeParam="record">
                UPDATE archetype_e2e_lock_users SET name=#{name} WHERE id=#{id}
              </update>
            </mapper>
            XML)));
        $reader = ReadRecordRegistry::create($this->first, $context);
        $writer = WriteRecordRegistry::create($this->first, $context);
        $client = $this->first->get('default');
        $tx = $client->getTransactionManager();
        foreach ([false, true] as $savepoint) {
            $original = $reader->read(1);
            if ($savepoint) {
                $tx->beginTransaction();
            }
            $tx->beginTransaction();
            $client->update("UPDATE " . self::TABLE . " SET status = 'temporary' WHERE id = 1");
            self::assertSame($original, $writer->hold(1));
            self::assertSame('temporary', $original->status);
            $tx->rollBack();
            self::assertSame($savepoint ? 1 : 0, $tx->getLevel());
            self::assertNull($context->snapshotMap->get(LockRecord::class, '1'));
            $fresh = $writer->read(1);
            self::assertNotSame($original, $fresh);
            self::assertSame('active', $fresh->status);
            if ($savepoint) {
                $tx->rollBack();
            }
        }
        $record = $reader->read(1);
        $record->id = 2;
        try {
            $this->first->withTransaction(['default'], fn() => $writer->hold(1));
            self::fail('A refresh must not replace an edited identifier.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('identifier changed', $error->getMessage());
        }
        self::assertSame(2, $record->id);
    }

    /** @dataProvider engines */
    public function testRollbackDiscardsAnUncommittedLockedRefresh(string $driver): void
    {
        $this->connect($driver);
        $snapshots = $this->owner->sessionContext()->snapshotMap;
        $original = $this->owner->find(1);
        $client = $this->first->get('default');
        $tx = $client->getTransactionManager();
        $tx->beginTransaction();
        $client->update("UPDATE " . self::TABLE . " SET name = 'temporary' WHERE id = 1");
        $locked = $this->owner->findForUpdate(1);
        self::assertSame($original, $locked);
        self::assertSame('temporary', $locked->name);
        self::assertTrue($tx->rollBack());
        self::assertSame('u1', $this->owner->find(1)->name);
        self::assertSame('u1', $snapshots->get(User::class, '1')['name']);
    }

    /** @dataProvider engines */
    public function testScheduledWriteCannotRestoreARolledBackLockedValue(string $driver): void
    {
        $this->connect($driver);
        $client = $this->first->get('default');
        $tx = $client->getTransactionManager();
        $registry = new MapperRegistry([User::class => $this->owner], $this->owner->sessionContext());
        $work = new UnitOfWork($registry, $tx);
        $mapper = $registry->getMapper(User::class);
        $entry = $mapper->find(1);

        $tx->beginTransaction();
        $entry->name = 'intermediate';
        $mapper->updateGraph($entry);
        $work->persist($entry);
        $tx->beginTransaction();
        $client->update("UPDATE " . self::TABLE . " SET name = 'temporary' WHERE id = 1");
        self::assertSame($entry, $mapper->findForUpdate(1));
        self::assertSame('temporary', $entry->name);
        self::assertTrue($tx->commit());
        self::assertTrue($tx->rollBack());

        $rejected = false;
        try {
            $work->flush();
        } catch (\LogicException $error) {
            self::assertStringContainsString('discarded locked refresh', $error->getMessage());
            $rejected = true;
        }
        self::assertSame('u1', $this->contender->find(1)->name);
        self::assertTrue($rejected);
        $work->clear();
        $fresh = $mapper->find(1);
        self::assertNotSame($entry, $fresh);
        self::assertSame('u1', $fresh->name);
        $fresh->name = 'correct';
        $work->flush();
        self::assertSame('correct', $this->second->get('default')->select('SELECT name FROM ' . self::TABLE . ' WHERE id = 1')[0]['name']);
    }

    /** @dataProvider engines */
    public function testRollbackOfLockedRefreshRespectsExplicitClearAndReattach(string $driver): void
    {
        $this->connect($driver);
        $client = $this->first->get('default');
        $tx = $client->getTransactionManager();
        $registry = new MapperRegistry([User::class => $this->owner], $this->owner->sessionContext());
        $work = new UnitOfWork($registry, $tx);
        $mapper = $registry->getMapper(User::class);
        $original = $mapper->find(1);
        $detached = clone $original;

        $tx->beginTransaction();
        $client->update("UPDATE " . self::TABLE . " SET name = 'temporary' WHERE id = 1");
        self::assertSame($original, $mapper->findForUpdate(1));
        self::assertSame('temporary', $original->name);
        $work->clearManagedState();
        $work->attach($detached);
        $detached->name = 'edited';
        self::assertTrue($tx->rollBack());

        self::assertSame($detached, $mapper->find(1));
        self::assertSame('u1', $registry->getSnapshotMap()->get(User::class, '1')['name']);
        $work->flush();
        self::assertSame('edited', $this->contender->find(1)->name);
    }

    /** @dataProvider engines */
    public function testLockedReadRefreshesManagedStateWithoutLosingEdits(string $driver): void
    {
        $this->connect($driver);
        $snapshots = $this->owner->sessionContext()->snapshotMap;
        $user = $this->owner->find(1);
        self::assertSame('u1', $user->name);
        $this->second->get('default')->update("UPDATE " . self::TABLE . " SET name = 'committed' WHERE id = 1");
        $this->first->withTransaction(['default'], function () use ($user, $snapshots, $driver): void {
            $locked = $this->owner->findForUpdate(1);
            self::assertSame($user, $locked);
            self::assertSame('committed', $locked->name);
            self::assertSame('committed', $snapshots->get(User::class, '1')['name']);
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
        });
        $user->name = 'unsaved';
        try {
            $this->first->withTransaction(['default'], fn() => $this->owner->findForUpdate(1));
            self::fail('A locked read would overwrite unsaved changes');
        } catch (\LogicException $error) {
            self::assertStringContainsString('unsaved changes', $error->getMessage());
        }
        self::assertSame('unsaved', $user->name);
        self::assertSame('committed', $snapshots->get(User::class, '1')['name']);
        $this->assertReleased();
        $this->first->withTransaction(['default'], function () use ($user, $driver): void {
            $fresh = $this->owner->detachedForUpdate(1);
            self::assertNotSame($user, $fresh);
            self::assertSame('committed', $fresh->name);
            self::assertSame($user, $this->owner->find(1));
            self::assertSame('unsaved', $user->name);
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
        });
    }

    /** @dataProvider engines */
    public function testUnitOfWorkKeepsThePrimaryLockUntilOuterCommit(string $driver): void
    {
        $this->connect($driver);
        $clients = new ClientRegistry();
        $clients->register('primary', fn() => $this->first->get('default'));
        $clients->register('replica', fn() => $this->second->get('default'));
        $clients->registerReadWrite('default', 'primary', 'replica', 0);
        $context = new SessionContext();
        $mappers = new MapperRegistry([User::class => PessimisticLockRegistry::create($clients, $context)], $context);
        $mapper = $mappers->getMapper(User::class);
        $tx = $clients->get('default')->getTransactionManager();
        $work = new UnitOfWork($mappers, $tx);

        $user = $mapper->find(1);
        $this->second->get('default')->update("UPDATE " . self::TABLE . " SET name = 'fresh' WHERE id = 1");
        $clients->withTransaction(['default'], function () use ($driver, $work, $mapper, $tx, $user): void {
            $work->transactional(static function () use ($mapper, $user): void {
                $locked = $mapper->findForUpdate(1);
                self::assertSame($user, $locked);
                self::assertSame('fresh', $locked->name);
                $locked->name .= '-saved';
            });
            self::assertSame(1, $tx->getLevel());
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
        });
        self::assertSame(0, $tx->getLevel());
        self::assertSame('fresh-saved', $this->contender->find(1)->name);
        self::assertSame('fresh-saved', $mappers->getSnapshotMap()->get(User::class, '1')['name']);
        $this->assertReleased();
    }

    /** @dataProvider engines */
    public function testLockCannotOverwriteAnObjectWithNoSnapshot(string $driver): void
    {
        $this->connect($driver);
        $snapshots = $this->owner->sessionContext()->snapshotMap;
        $user = $this->owner->find(1);
        $snapshots->remove(User::class, '1');
        $this->second->get('default')->update("UPDATE " . self::TABLE . " SET name = 'changed' WHERE id = 1");
        try {
            $this->first->withTransaction(['default'], fn() => $this->owner->findForUpdate(1));
            self::fail('A locked read cannot verify an object without a snapshot.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('missing snapshot', $error->getMessage());
        }
        self::assertSame('u1', $user->name);
        self::assertNull($snapshots->get(User::class, '1'));
        $this->assertReleased();
    }

    /** @dataProvider engines */
    public function testLockedPageAndStreamRefreshTheSameManagedObject(string $driver): void
    {
        $this->connect($driver);
        $user = $this->owner->find(1);
        $other = $this->second->get('default');
        $other->update("UPDATE " . self::TABLE . " SET name = 'page' WHERE id = 1");
        $this->first->withTransaction(['default'], function () use ($user, $driver): void {
            $scope = $this->createStub(PolicyScopeProvider::class);
            $scope->method('providePolicyScope')->willReturn(new SqlPolicyScope('status = :status', ['status' => 'active']));
            $criteria = (new UserCriteria())->whereIdEq(1)->orderByIdAsc();
            $page = (new UserPage())->limit(1)->offset(0);
            self::assertSame([], $this->owner->pageForShare($scope, (new UserCriteria())->whereIdEq(2), $page));
            self::assertSame([$user], $this->owner->pageForShare($scope, $criteria, $page));
            self::assertSame('page', $user->name);
            $this->assertConflict($driver, fn() => $this->contender->getNowait(1));
        });
        $other->update("UPDATE " . self::TABLE . " SET name = 'stream' WHERE id = 1");
        $this->first->withTransaction(['default'], function () use ($user, $driver): void {
            $users = iterator_to_array($this->owner->streamForUpdate());
            self::assertSame($user, $users[0]);
            self::assertSame('stream', $user->name);
            self::assertSame($users[1], $this->owner->find(2));
            $this->assertConflict($driver, fn() => $this->contender->getNowait(2));
        });
        $this->assertReleased();
    }

    private function assertConflict(string $driver, callable $operation): void
    {
        try {
            $this->second->withTransaction(['default'], $operation);
            self::fail('The competing transaction acquired a conflicting lock.');
        } catch (\PDOException $error) {
            if ($driver === 'pgsql') {
                self::assertSame('55P03', $error->getCode());
            } else {
                self::assertContains($error->errorInfo[1], [1205, 3572]);
            }
        }
        self::assertSame(0, $this->second->get('default')->getTransactionManager()->getLevel());
    }

    private function assertReleased(): void
    {
        $rows = $this->second->withTransaction(['default'], fn() => $this->contender->getNowait(1));
        self::assertSame(1, (int)$rows[0]['id']);
    }
}
