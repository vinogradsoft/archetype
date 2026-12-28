<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Codegen\Runtime\MapperHelper;
use Archetype\Codegen\User\ExampleGeneratedId\User as GeneratedUser;
use Archetype\Codegen\User\ExampleOptimisticFields\User as VersionedUser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\E2E\User\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\OptimisticLockException;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\CachePublication;
use Test\Support\CollectionUpsert;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;
use Test\Support\TenantUpsert;

final class DbE2eCrudTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_users';

    private static ?string $registryClass = null;

    public function testPostgresCaughtStatementErrorCannotProduceAFalseCommit(): void
    {
        $clients = ServerDatabase::registry('pgsql');
        $client = $clients->get('default');
        $tx = $client->getTransactionManager();
        $client->update('CREATE TEMP TABLE caught_failure (id INTEGER PRIMARY KEY)');
        $hooks = [];
        try {
            $clients->withTransaction(['default'], static function () use ($client, $tx, &$hooks): void {
                $tx->addAfterCommitCallback(static function () use (&$hooks): void {
                    $hooks[] = 'commit';
                });
                $tx->addAfterRollbackCallback(static function () use (&$hooks): void {
                    $hooks[] = 'rollback';
                });
                $client->insert('INSERT INTO caught_failure VALUES (1)');
                try {
                    $client->insert('INSERT INTO caught_failure VALUES (:id)', ['id' => 1]);
                } catch (\PDOException $error) {
                    self::assertSame('23505', $error->getCode());
                }
            });
            self::fail('PostgreSQL cannot commit a failed transaction.');
        } catch (\RuntimeException $failure) {
            self::assertSame('23505', $failure->getPrevious()?->getCode());
        }
        self::assertSame(['rollback'], $hooks);
        self::assertSame(0, $tx->getLevel());
        self::assertSame([], $client->select('SELECT * FROM caught_failure'));

        $tx->beginTransaction();
        $client->insert('INSERT INTO caught_failure VALUES (2)');
        $tx->beginTransaction();
        try {
            $client->select('SELECT 1 / 0');
        } catch (\PDOException $error) {
            self::assertSame('22012', $error->getCode());
        }
        self::assertTrue($tx->rollBack());
        self::assertSame(1, $tx->getLevel());
        self::assertTrue($tx->commit());
        self::assertSame(2, (int)$client->select('SELECT id FROM caught_failure')[0]['id']);
    }

    public function testPostgresLocalBindingFailureDoesNotDiscardAHealthyTransaction(): void
    {
        $clients = ServerDatabase::registry('pgsql');
        $client = $clients->get('default');
        $client->update('CREATE TEMP TABLE local_error (id INTEGER PRIMARY KEY)');
        $clients->withTransaction(['default'], static function () use ($client): void {
            $client->insert('INSERT INTO local_error VALUES (1)');
            try {
                $client->select('SELECT CAST(:id AS integer) AS id', ['wrong' => 1]);
                self::fail('Expected an invalid binding.');
            } catch (\PDOException $error) {
                self::assertSame('HY093', $error->getCode());
            }
        });
        self::assertSame(1, (int)$client->select('SELECT id FROM local_error')[0]['id']);
    }

    public static function failureOrder(): iterable
    {
        yield 'binding error first' => [['HY093', '22012', '25P02']];
        yield 'server error first' => [['22012', 'HY093', '25P02']];
    }

    /** @dataProvider failureOrder */
    public function testAbortedPostgresCommitPreservesTheServerCause(array $states): void
    {
        $clients = ServerDatabase::registry('pgsql');
        $client = $clients->get('default');
        $tx = $client->getTransactionManager();
        $tx->beginTransaction();
        $cause = null;
        try {
            foreach ($states as $state) {
                try {
                    match ($state) {
                        'HY093' => $client->select('SELECT CAST(:id AS integer)', ['wrong' => 1]),
                        '22012' => $client->select('SELECT 1 / 0'),
                        '25P02' => $client->select('SELECT 1'),
                    };
                    self::fail('Expected SQLSTATE ' . $state);
                } catch (\PDOException $error) {
                    self::assertSame($state, $error->getCode());
                    if ($state === '22012') {
                        $cause = $error;
                    }
                }
            }
            try {
                $tx->commit();
                self::fail('An aborted transaction must fail at commit.');
            } catch (\PDOException $error) {
                self::assertSame($cause, $error);
            }
        } finally {
            $tx->rollBack();
        }
    }

    public function testPostgresDeferredConstraintRollsBackTheGeneratedStateAtCommit(): void
    {
        $clients = ServerDatabase::registry('pgsql');
        $client = $clients->get('default');
        $tx = $client->getTransactionManager();
        $client->update('CREATE TEMP TABLE keys_at_commit (id SERIAL PRIMARY KEY, label TEXT UNIQUE DEFERRABLE INITIALLY DEFERRED)');
        $client->insert("INSERT INTO keys_at_commit (label) VALUES ('duplicate')");
        $tx->beginTransaction();
        $rolledBack = false;
        $tx->addAfterRollbackCallback(static function () use (&$rolledBack): void {
            $rolledBack = true;
        });
        $client->insert("INSERT INTO keys_at_commit (label) VALUES ('duplicate')");
        try {
            $tx->commit();
            self::fail('Deferred uniqueness must be checked at commit.');
        } catch (\PDOException $error) {
            self::assertSame('23505', $error->getCode());
            if ($tx->getLevel() > 0) {
                $tx->rollBack();
            }
        }
        self::assertTrue($rolledBack);
        self::assertSame(0, $tx->getLevel());
        self::assertCount(1, $client->select('SELECT id FROM keys_at_commit'));
    }

    public function testPostgresRestoresGeneratedKeysOnRollback(): void
    {
        $clients = ServerDatabase::registry('pgsql');
        $this->assertKeyRollback($clients, 'SERIAL', 'Pg', ' returning="id"');
    }

    public function testMysqlRestoresGeneratedKeysOnRollback(): void
    {
        $clients = ServerDatabase::registry('mysql');
        $this->assertKeyRollback($clients, 'INTEGER AUTO_INCREMENT', 'My', ' keyProperty="user.id"');
    }

    public function testMysqlDuplicateDoesNotAbortTheWholeTransaction(): void
    {
        $clients = ServerDatabase::registry('mysql');
        $client = $clients->get('default');
        $client->update('CREATE TEMPORARY TABLE mysql_keys (id INTEGER PRIMARY KEY) ENGINE=InnoDB');
        $clients->withTransaction(['default'], static function () use ($client): void {
            $client->insert('INSERT INTO mysql_keys VALUES (1)');
            try {
                $client->insert('INSERT INTO mysql_keys VALUES (1)');
                self::fail('The primary key must be unique.');
            } catch (\PDOException $error) {
                self::assertSame(1062, $error->errorInfo[1]);
            }
            $client->insert('INSERT INTO mysql_keys VALUES (2)');
        });
        self::assertCount(2, $client->select('SELECT * FROM mysql_keys'));
    }

    private function assertKeyRollback(ClientRegistry $clients, string $idType, string $prefix, string $attributes): void
    {
        $client = $clients->get('default');
        $client->update("CREATE TEMPORARY TABLE users (id {$idType} PRIMARY KEY, email VARCHAR(80) UNIQUE)");
        $xml = file_get_contents(ProjectRoot::path('tests/fixtures/xml/write-graph/write-graph-generated-id.xml'));
        $draft = (new MapperXmlParser())->parseDraft(str_replace(
            '<insert id="insertUser">', '<insert id="insertUser"' . $attributes . '>', $xml
        ));
        $draft->mapper->setClassPrefix($prefix . 'UserKeys');
        $mapping = (new MappingCompiler())->compileDraft($draft);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $class = $mapping->mapper->getNamespace() . '\\' . $prefix . 'UserKeysRegistry';
        $context = new SessionContext();
        $registry = new MapperRegistry([GeneratedUser::class => $class::create($clients, $context)], $context);
        $tx = $client->getTransactionManager();
        $work = new UnitOfWork($registry, $tx);
        $user = new GeneratedUser();
        MapperHelper::assignKey($user, 'email', 'original');

        $tx->beginTransaction();
        $work->persist($user);
        $work->flush();
        $key = MapperHelper::readKey($user, 'id');
        self::assertGreaterThan(0, $key);
        self::assertSame($user, $registry->getIdentityMap()->get(GeneratedUser::class, (string)$key));
        $tx->rollBack();
        self::assertNull(MapperHelper::readKey($user, 'id'));
        self::assertNull($registry->getIdentityMap()->get(GeneratedUser::class, (string)$key));
        self::assertNull($registry->getSnapshotMap()->get(GeneratedUser::class, (string)$key));

        $client->insert("INSERT INTO users (id, email) VALUES ({$key}, 'other')");
        $work->persist($user);
        $work->flush();
        self::assertGreaterThan($key, MapperHelper::readKey($user, 'id'));
        self::assertSame(['other', 'original'], array_column($client->select('SELECT email FROM users ORDER BY id'), 'email'));
    }

    public function testPostgresRejectsImplicitKeysBeforeWritingThroughThePrimary(): void
    {
        $registry = new ClientRegistry();
        $registry->registerPdoPg('primary', ServerDatabase::parameters('pgsql'));
        $registry->registerReadWrite('default', 'primary');
        $client = $registry->get('primary');
        $client->update('CREATE TEMP TABLE generated_keys (id SERIAL PRIMARY KEY, label TEXT)');
        $client->update('CREATE TEMP TABLE manual_keys (id INTEGER PRIMARY KEY)');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\PgKeys" interface="Test\E2E\PgKeyWriter">
  <insert id="implicit">INSERT INTO generated_keys (label) VALUES (#{label})</insert>
  <insert id="explicit" returning="id">INSERT INTO generated_keys (label) VALUES (#{label})</insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = \Test\Generated\PgKeys\PgKeysRegistry::create($registry, new SessionContext());
        try {
            $mapper->implicit('blocked');
            self::fail('An implicit sequence lookup must fail before the INSERT');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('lastInsertId', $e->getMessage());
            self::assertStringContainsString('returning', $e->getMessage());
        }
        self::assertSame([], $client->select('SELECT * FROM generated_keys'));
        self::assertSame(1, $mapper->explicit('saved'));
        $result = $client->insert('INSERT INTO manual_keys (id) VALUES (123) RETURNING id');
        self::assertSame(123, (int)$result['rows'][0]['id']);
        self::assertNull($result['lastInsertId']);
        self::assertNull($client->insert('INSERT INTO manual_keys (id) VALUES (124)')['lastInsertId']);
    }

    public function testPostgresTenantUpsertExecutesOneStatementPerCall(): void
    {
        TenantUpsert::check(ServerDatabase::registry('pgsql'));
    }

    public function testPostgresQuotedNameDoesNotProveAnUnquotedUpsertKey(): void
    {
        $clients = ServerDatabase::registry('pgsql');
        CollectionUpsert::seed($clients);
        $db = $clients->get('default');
        $db->update('ALTER TABLE comments ADD COLUMN "ID" INT, ALTER COLUMN id SET DEFAULT 10');
        $registry = CollectionUpsert::registry('QuotedId', [
            'INSERT INTO comments (org_id, id,' => 'INSERT INTO comments (org_id, "ID",',
        ], SqlDialect::PgSql);
        $writer = $registry::create($clients, new SessionContext());
        $comment = clone $writer->byId(7, 10);
        $comment->id = 99;
        $comment->postId = 2;
        self::assertTrue($writer->put($comment));
        self::assertSame(2, $db->select('SELECT post_id FROM comments WHERE org_id = 7 AND id = 10')[0]['post_id']);
        self::assertSame(2, $writer->byId(7, 10)->postId);
        self::assertNull($writer->byId(7, 99));
    }

    /** @dataProvider batchDrivers */
    public function testCollectionUpsertCanMoveARowSelectedByAnotherUniqueIndex(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        CollectionUpsert::seed($clients);
        CollectionUpsert::checkAlternateKey($clients, $cache, $cache);
    }

    /** @dataProvider batchDrivers */
    public function testCachePublicationAcrossDatabaseSessions(string $driver): void
    {
        $db = ServerDatabase::registry($driver)->get('default');
        $peer = ServerDatabase::registry($driver)->get('default');
        $connection = $driver === 'pgsql' ? 'SELECT pg_backend_pid()' : 'SELECT CONNECTION_ID()';
        self::assertNotSame($db->select($connection), $peer->select($connection));
        $registry = CachePublication::registry();
        foreach (CachePublication::scenarios($driver !== 'pgsql') as [$operation, $finish]) {
            $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
            CachePublication::seed($db);
            try {
                $case = new CachePublication($db, $peer, $cache, $cache, $registry);
                $case->check($operation, $finish);
            } finally {
                $tx = $db->getTransactionManager();
                while ($tx->getLevel() > 0) {
                    $tx->rollBack();
                }
                $db->update('DROP TABLE cache_projects');
                $db->update('DROP TABLE cache_users');
            }
        }
    }

    public function testMysqlUpsertWithExplicitScopeCanMatchEitherUniqueIndex(): void
    {
        $clients = ServerDatabase::registry('mysql');
        $db = $clients->get('default');
        $target = $db->providerCapabilities()->dialect;
        $db->update('CREATE TEMPORARY TABLE local_tags (
            org_id INT NOT NULL, id INT NOT NULL, slug VARCHAR(32) NOT NULL, note VARCHAR(32) NOT NULL,
            PRIMARY KEY (org_id, id), UNIQUE (org_id, slug)
        )');
        $insert = 'INSERT INTO local_tags (org_id, id, slug, note) VALUES (:org, :id, :slug, :note)';
        foreach (['Auto' => null, 'Fixed' => $target] as $mode => $dialect) {
            $xml = <<<XML
<mapper namespace="Test\Generated\LocalTags{$mode}" interface="Test\E2E\LocalTags" tenantColumn="org_id" tenantParam="org">
  <sql id="values">INSERT INTO local_tags (org_id, id, slug, note) VALUES (#{org}, #{id}, #{slug}, #{note})</sql>
  <insert id="put" applyTenantScope="false" upsert="mysql" upsertConflict="org_id,id" upsertUpdate="note">
    <include refid="values"/>
  </insert>
  <insert id="keep" applyTenantScope="false" upsert="mysql" upsertConflict="org_id,id">
    <include refid="values"/>
  </insert>
</mapper>
XML;
            $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            GeneratedClasses::load((new StubGenerator())->generate($mapping));
            $tags = ($mapping->symbols->registry)::create($clients, new SessionContext());
            $db->delete('DELETE FROM local_tags');
            $calls = [];
            $db->setLogger(static function (string $kind, string $sql, ?array $values) use (&$calls): void {
                $calls[] = [$kind, $sql, $values];
            });
            self::assertTrue($tags->put(1, 7, 'a', 'first'));
            self::assertTrue($tags->put(2, 7, 'a', 'second'));
            self::assertTrue($tags->put(1, 7, 'b', 'by id'));
            self::assertTrue($tags->put(1, 8, 'a', 'by slug'));
            self::assertFalse($tags->keep(1, 9, 'a', 'ignored'));
            $db->setLogger(null);
            $update = $insert . ' ON DUPLICATE KEY UPDATE note = VALUES(note)';
            self::assertSame([
                ['insert', $update, ['org' => 1, 'id' => 7, 'slug' => 'a', 'note' => 'first']],
                ['insert', $update, ['org' => 2, 'id' => 7, 'slug' => 'a', 'note' => 'second']],
                ['insert', $update, ['org' => 1, 'id' => 7, 'slug' => 'b', 'note' => 'by id']],
                ['insert', $update, ['org' => 1, 'id' => 8, 'slug' => 'a', 'note' => 'by slug']],
                ['insert', $insert . ' ON DUPLICATE KEY UPDATE org_id = org_id',
                    ['org' => 1, 'id' => 9, 'slug' => 'a', 'note' => 'ignored']],
            ], $calls);
            self::assertSame([
                ['org_id' => 1, 'id' => 7, 'slug' => 'a', 'note' => 'by slug'],
                ['org_id' => 2, 'id' => 7, 'slug' => 'a', 'note' => 'second'],
            ], $db->select('SELECT * FROM local_tags ORDER BY org_id'));
        }
    }

    /** @dataProvider batchDrivers */
    public function testGeneratedUpsertHandlesInsertConflictAndEmptyUpdate(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        $db = $clients->get('default');
        $db->update('CREATE TEMPORARY TABLE upsert_notes (id INTEGER PRIMARY KEY, title VARCHAR(60))');

        $compiled = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Notes" interface="Test\E2E\UpsertNotes">
  <insert id="savePg" upsert="pg" upsertConflict="id" upsertUpdate="title" returning="id">
    INSERT INTO upsert_notes (id, title) VALUES (#{id}, #{title}); --comment ON CONFLICT
  </insert>
  <insert id="keepPg" upsert="pg" upsertConflict="id" upsertUpdate="" returning="id">
    INSERT INTO upsert_notes (id, title) VALUES (#{id}, #{title})
  </insert>
  <insert id="saveMy" upsert="mysql" upsertConflict="id" upsertUpdate="title">
    INSERT INTO upsert_notes (id, title) VALUES (#{id}, #{title}); # ON DUPLICATE KEY
  </insert>
  <insert id="keepMy" upsert="mysql" upsertConflict="id" upsertUpdate="">
    INSERT INTO upsert_notes (id, title) VALUES (#{id}, #{title})
  </insert>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($compiled));
        $mapper = \Test\Generated\Notes\NotesRegistry::create($clients, new SessionContext());
        $titles = static fn(): array => array_column($db->select('SELECT title FROM upsert_notes ORDER BY id'), 'title');
        if ($driver === 'pgsql') {
            self::assertSame(10, $mapper->savePg(10, 'first'));
            self::assertSame(['first'], $titles());
            self::assertSame(10, $mapper->savePg(10, 'updated'));
            self::assertNull($mapper->keepPg(10, 'ignored'));
            self::assertSame(20, $mapper->keepPg(20, 'another'));
        } else {
            $mapper->saveMy(10, 'first');
            self::assertSame(['first'], $titles());
            $mapper->saveMy(10, 'updated');
            $mapper->keepMy(10, 'ignored');
            $mapper->keepMy(20, 'another');
        }
        self::assertSame(['updated', 'another'], $titles());
    }

    /** @dataProvider batchDrivers */
    public function testAutoAndFixedUpsertsSendTheSameBindingsToTheDriver(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        $db = $clients->get('default');
        $target = $db->providerCapabilities()->dialect;
        $db->update('CREATE TEMPORARY TABLE upsert_titles (id INTEGER PRIMARY KEY, title VARCHAR(60))');
        $xml = <<<'XML'
<mapper namespace="Test\Generated\NAME">
  <insert id="put" upsert="pg" upsertConflict="id" upsertUpdate="title" returning="id">
    INSERT INTO upsert_titles (id, title) VALUES (#{id}, (ARRAY['unused', CAST(#{title} AS TEXT)])[#{idx}]); --end #{ignored}
  </insert>
  <insert id="put" profile="mysql" upsert="mysql" upsertConflict="id" upsertUpdate="title">
    INSERT INTO upsert_titles (id, title) VALUES (#{id}, CONCAT('it\'s ', #{title})); # #{ignored}
  </insert>
</mapper>
XML;
        $profile = $driver === 'pgsql' ? null : 'mysql';
        $executed = [];
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        foreach (['Auto' => null, 'Fixed' => $target] as $mode => $dialect) {
            $name = 'Upsert' . $mode . $target->name;
            $compiled = (new MappingCompiler())->compileXml(str_replace('NAME', $name, $xml), profile: $profile, dialect: $dialect);
            GeneratedClasses::load((new StubGenerator())->generate($compiled));
            $class = $compiled->symbols->dataAccess;
            $access = new $class($clients);
            $values = ['id' => 7, 'title' => $mode];
            if ($driver === 'pgsql') {
                $values['idx'] = 2;
            }
            $access->put(...$values);
            self::assertSame([[$compiled->dml('put')->sql->forDialect($target)->sql, $values]], $calls);
            $executed[$mode] = $calls[0][0];
            $calls = [];
        }
        self::assertSame($executed['Auto'], $executed['Fixed']);
        self::assertSame([['title' => $driver === 'pgsql' ? 'Fixed' : "it's Fixed"]], $db->select('SELECT title FROM upsert_titles'));
    }

    public function testPostgresUpsertUsesTheReturnedRowInsteadOfTheSequence(): void
    {
        $registry = ServerDatabase::registry('pgsql');
        $client = $registry->get('default');
        $client->update('CREATE TEMP TABLE upsert_tags (id SERIAL PRIMARY KEY, name TEXT UNIQUE, hits INTEGER)');
        $client->insert("INSERT INTO upsert_tags (name, hits) VALUES ('one', 1), ('two', 2)");
        $sql = "INSERT INTO upsert_tags (name, hits) VALUES ('one', 3) ON CONFLICT (name) DO UPDATE SET hits=excluded.hits";
        $result = $client->insert($sql);
        self::assertSame(1, $result['rowCount']);
        self::assertSame(1, (int)$client->select('SELECT id FROM upsert_tags WHERE hits = 3')[0]['id']);
        self::assertNull($result['lastInsertId']);
        $result = $client->insert($sql . ' RETURNING id');
        self::assertSame(1, (int)$result['rows'][0]['id']);
        self::assertNull($result['lastInsertId']);
    }

    public function testPostgresPrepareModeMatchesConnectionConfig(): void
    {
        $params = ServerDatabase::parameters('pgsql');
        foreach ([false, true] as $emulate) {
            $registry = new ClientRegistry();
            $registry->registerPdoPg('default', $params + ['emulate_prepares' => $emulate]);
            $client = $registry->get('default');
            $row = $client->select('SELECT CAST(:v AS integer) AS bind_probe', ['v' => 42]);
            self::assertSame(42, (int)$row[0]['bind_probe']);
            $prepared = $client->select(
                "SELECT count(*) AS n FROM pg_prepared_statements WHERE statement LIKE 'SELECT CAST(% AS integer) AS bind_probe'"
            );
            self::assertSame((int)!$emulate, (int)$prepared[0]['n']);
        }
    }

    public function testMysqlPrepareModeMatchesConnectionConfig(): void
    {
        $params = ServerDatabase::parameters('mysql');
        foreach ([false, true] as $emulate) {
            $registry = new ClientRegistry();
            $registry->registerPdoMy('default', $params + ['emulate_prepares' => $emulate ? 'on' : 'off']);
            $client = $registry->get('default');
            $count = static function () use ($client): array {
                $status = array_column($client->select(
                    "SHOW SESSION STATUS WHERE Variable_name IN ('Com_stmt_prepare','Com_stmt_reprepare','Com_stmt_execute')"
                ), 'Value', 'Variable_name');
                // MySQL may prepare SELECT :v again when it first receives an integer.
                return [
                    (int)$status['Com_stmt_prepare'] - (int)($status['Com_stmt_reprepare'] ?? 0),
                    (int)$status['Com_stmt_execute'],
                ];
            };
            // Subtract the status query's own contribution, including on MariaDB.
            $first = $count();
            $before = $count();
            $control = [$before[0] - $first[0], $before[1] - $first[1]];
            $native = (int)!$emulate;
            foreach ([[42, $native], [43, 0], ['0042', $native]] as [$value, $prepares]) {
                $row = $client->select('SELECT :v AS bind_probe', ['v' => $value]);
                self::assertSame($value, $row[0]['bind_probe']);
                $after = $count();
                self::assertSame($prepares, $after[0] - $before[0] - $control[0]);
                self::assertSame($native, $after[1] - $before[1] - $control[1]);
                $before = $after;
            }
        }
    }

    public function testMysqlBindsRepeatedNamesInGeneratedAndDirectSql(): void
    {
        $params = ServerDatabase::parameters('mysql');
        foreach ([false, true] as $emulate) {
            foreach ([0, 1] as $capacity) {
                $registry = new ClientRegistry();
                $registry->registerPdoMy('default', $params + [
                    'emulate_prepares' => $emulate,
                    'statement_cache_size' => $capacity,
                ]);
                $client = $registry->get('default');
                $mapper = $this->createMapper($registry);
                foreach (['alpha', 'beta'] as $value) {
                    $pair = [['value_one' => $value, 'value_two' => $value]];
                    self::assertSame($pair, $mapper->repeatedValue($value));
                    self::assertSame($pair, $mapper->conditionalValue($value, true));
                    self::assertSame([['value_one' => $value]], $mapper->conditionalValue($value, false));
                }

                $sql = "SELECT :v AS a, :v AS b, :v__dup2 AS c, ':v' AS literal";
                self::assertSame([['a' => 'x', 'b' => 'x', 'c' => 'y', 'literal' => ':v']],
                    $client->select($sql, ['v' => 'x', 'v__dup2' => 'y']));
                self::assertSame([['a' => null, 'b' => null, 'c' => 'z', 'literal' => ':v']],
                    $client->select($sql, [':v__dup2' => 'z', ':v' => [null, \PDO::PARAM_NULL]]));
                $row = $client->select($sql, ['v' => [7, \PDO::PARAM_INT], 'v__dup2' => 'other'])[0];
                self::assertSame([7, 7, 'other'], [(int)$row['a'], (int)$row['b'], $row['c']]);
                self::assertSame(['a' => 'fresh', 'b' => 'fresh', 'c' => 'end', 'literal' => ':v'],
                    iterator_to_array($client->selectStream($sql, ['v' => 'fresh', 'v__dup2' => 'end']))[0]);
            }
        }
    }

    public function testPostgresColumnStreams(): void
    {
        $this->checkColumnStreams('pgsql', ServerDatabase::parameters('pgsql'));
    }

    public function testMysqlCachedLockingReadKeepsTextKeyAfterTypedNumber(): void
    {
        $params = ServerDatabase::parameters('mysql');
        $registry = $this->readRegistry('mysql', $params, false, 8);
        $client = $registry->get('default');
        $client->update('CREATE TEMPORARY TABLE lock_keys (id VARCHAR(32) PRIMARY KEY) ENGINE=InnoDB');
        $client->update("INSERT INTO lock_keys VALUES ('0'), ('1'), ('7'), ('other'), ('fresh')");
        $registry->withTransaction(['default'], static function () use ($client): void {
            $sql = 'SELECT id FROM lock_keys WHERE id = :key FOR UPDATE';
            foreach ([[7, \PDO::PARAM_INT], [true, 'bool']] as $number) {
                self::assertSame([['id' => (string)$number[0]]], $client->select($sql, ['key' => $number]));
                $hits = $client->statementCacheStats()['hits'];
                self::assertSame([['id' => (string)$number[0]]], $client->select($sql, ['key' => $number]));
                self::assertSame($hits + 1, $client->statementCacheStats()['hits']);
                self::assertSame([['id' => 'fresh']], $client->select($sql, ['key' => 'fresh']));
                self::assertSame([['id' => 'other']], $client->select($sql, ['key' => ['other', 'string']]));
            }
            $positional = 'SELECT ? AS left_key, ? AS right_key';
            self::assertSame(['7', 'first'], array_map('strval', array_values($client->select($positional, [[7, 'int'], 'first'])[0])));
            self::assertSame(['next', '8'], array_map('strval', array_values($client->select($positional, ['next', [8, 'int']])[0])));
        });
    }

    public function testMysqlColumnStreams(): void
    {
        $this->checkColumnStreams('mysql', ServerDatabase::parameters('mysql'));
    }

    public function testMysqlUnbufferedConnectionCanBeReusedAfterStreamMappingError(): void
    {
        $params = ServerDatabase::parameters('mysql');
        $registry = new ClientRegistry();
        $registry->registerPdoMy('default', $params + [
            'db_options' => [\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY => false],
        ]);
        $mapper = $this->createMapper($registry);
        $failed = $mapper->streamMissing();
        try {
            iterator_to_array($failed);
            self::fail('Required scalar accepted a null');
        } catch (\RuntimeException $error) {
            // Both the failed iterator and the exception are still in scope on the next query.
            self::assertSame(['next'], iterator_to_array($mapper->streamValues('next', false)));
            self::assertSame('Null value returned for streamMissing', $error->getMessage());
            self::assertFalse($failed->valid());
        }
    }

    public static function bindingConfigurations(): iterable
    {
        foreach (['pgsql', 'mysql'] as $driver) {
            foreach (['native' => false, 'emulated' => true] as $mode => $emulate) {
                foreach ([0, 4] as $capacity) {
                    yield "{$driver} {$mode} cache {$capacity}" => [$driver, $emulate, $capacity];
                }
            }
        }
    }

    /** @dataProvider bindingConfigurations */
    public function testBooleanAndLimitBindings(string $driver, bool $emulate, int $capacity): void
    {
        $params = ServerDatabase::parameters($driver);
        $client = $this->readRegistry($driver, $params, $emulate, $capacity)->get('default');
        $client->update('CREATE TEMPORARY TABLE bool_probe (id INT PRIMARY KEY, enabled BOOLEAN NULL)');
        foreach ([false, true, null, false] as $id => $flag) {
            $client->insert('INSERT INTO bool_probe (id, enabled) VALUES (:id, :flag)', ['id' => $id, 'flag' => $flag]);
        }
        $client->update('UPDATE bool_probe SET enabled = ? WHERE id = ?', [false, 1]);
        $client->update('UPDATE bool_probe SET enabled = ? WHERE id = ?', [true, 3]);
        $sql = 'SELECT CASE WHEN enabled IS NULL THEN 2 WHEN enabled THEN 1 ELSE 0 END AS v FROM bool_probe ORDER BY id';
        self::assertSame([0, 0, 2, 1], array_map('intval', array_column($client->select($sql), 'v')));
        self::assertSame([2, 1], array_map('intval', iterator_to_array(
            $client->selectStream($sql . ' LIMIT :n OFFSET :start', ['n' => 2, 'start' => 2], true),
        )));
    }

    /** @dataProvider bindingConfigurations */
    public function testStreamParameterBytesAndRepeatedNames(string $driver, bool $emulate, int $capacity): void
    {
        $params = ServerDatabase::parameters($driver);
        $client = $this->readRegistry($driver, $params, $emulate, $capacity)->get('default');
        $type = $driver === 'pgsql' ? 'BYTEA' : 'BLOB';
        $client->update("CREATE TEMPORARY TABLE bytes_probe (id INT PRIMARY KEY, a {$type}, b {$type})");
        $items = ["a\0b", "\xff\x0A", ''];
        foreach ($items as $id => $bytes) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            try {
                $client->insert('INSERT INTO bytes_probe VALUES (:id, :value, :value)', [
                    'id' => $id, 'value' => $id === 1 ? [$stream, 'stream'] : $stream,
                ]);
            } finally {
                fclose($stream);
            }
        }
        $hex = $driver === 'pgsql'
            ? "encode(a, 'hex') AS x, encode(b, 'hex') AS y"
            : 'LOWER(HEX(a)) AS x, LOWER(HEX(b)) AS y';
        $rows = $client->select("SELECT {$hex} FROM bytes_probe ORDER BY id");
        self::assertSame(array_map(bin2hex(...), $items), array_column($rows, 'x'));
        self::assertSame(array_map(bin2hex(...), $items), array_column($rows, 'y'));
    }

    public function testPostgresCachedQueriesCannotReuseConsumedByteaStreams(): void
    {
        $clients = $this->readRegistry('pgsql', ServerDatabase::parameters('pgsql'), false, 4);
        $xml = <<<'XML'
<mapper namespace="Test\E2E\BinaryProbe" interface="Test\E2E\BinaryProbeRepository">
  <resultMap id="Asset" type="Test\E2E\BinaryAsset" cacheUsage="read_only">
    <id property="id" column="id"/>
    <result property="name" column="name"/>
    <result property="content" column="content"/>
  </resultMap>
  <select id="bytes" resultType="array" cacheTtl="60">SELECT decode('610062', 'hex') AS content</select>
  <select id="asset" resultMap="Asset" lookup="primaryKey">
    SELECT id, name, content FROM assets WHERE id = #{id}
  </select>
</mapper>
XML;
        $clients->get('default')->update('CREATE TEMPORARY TABLE assets (id INT PRIMARY KEY, name TEXT, content BYTEA)');
        $clients->get('default')->insert("INSERT INTO assets VALUES (1, 'a', decode('610062', 'hex'))");
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        for ($i = 0; $i < 2; ++$i) {
            $mapper = BinaryProbe\BinaryProbeRegistry::create($clients, new SessionContext(), $cache);
            $value = $mapper->bytes()[0]['content'];
            self::assertTrue(is_resource($value));
            self::assertSame("a\0b", stream_get_contents($value));
            $asset = $mapper->asset(1);
            self::assertSame('a', $asset->name);
            self::assertSame("a\0b", stream_get_contents($asset->content));
        }
        self::assertFalse($mapper->containsEntity(BinaryAsset::class, 1));
    }

    public function testPostgresReorderedParameters(): void
    {
        $this->checkReorderedParameters('pgsql', ServerDatabase::parameters('pgsql'));
    }

    public function testMysqlReorderedParameters(): void
    {
        $this->checkReorderedParameters('mysql', ServerDatabase::parameters('mysql'));
    }

    private function readRegistry(string $driver, array $params, bool $emulate, int $capacity): ClientRegistry
    {
        $registry = new ClientRegistry();
        $config = ['emulate_prepares' => $emulate, 'statement_cache_size' => $capacity] + $params;
        if ($driver === 'pgsql') {
            $registry->registerPdoPg('default', $config);
        } else {
            $registry->registerPdoMy('default', $config);
        }
        return $registry;
    }

    private function checkReorderedParameters(string $driver, array $params): void
    {
        foreach ([false, true] as $emulate) {
            foreach ([0, 1] as $capacity) {
                $registry = $this->readRegistry($driver, $params, $emulate, $capacity);
                $client = $registry->get('default');
                $sql = 'SELECT :x AS a, :y AS b';
                self::assertSame([['a' => 'a1', 'b' => 'b1']], $client->select($sql, ['x' => 'a1', 'y' => 'b1']));
                self::assertSame(['a2'], iterator_to_array($client->selectStream($sql, [
                    'y' => [null, \PDO::PARAM_NULL], 'x' => ['a2', 'string'],
                ], firstColumn: true)));
                self::assertSame([['a' => null, 'b' => 'b3']], $client->select($sql, ['x' => null, 'y' => 'b3']));
                self::assertSame([['a' => 'a4', 'b' => 'b4']], $client->select($sql, [
                    'y' => ['b4', 'string'], 'x' => 'a4',
                ]));
                $stats = $client->statementCacheStats();
                self::assertSame($capacity, $stats['misses']);
                self::assertSame($capacity * 3, $stats['hits']);
            }
        }
    }

    private function checkColumnStreams(string $driver, array $params): void
    {
        foreach ([false, true] as $emulate) {
            foreach ([0, 128] as $capacity) {
                $registry = $this->readRegistry($driver, $params, $emulate, $capacity);
                $mapper = $this->createMapper($registry);
                self::assertSame([false, null, true], iterator_to_array($mapper->streamFlags()));
                try {
                    iterator_to_array($mapper->streamMissing());
                    self::fail('Required scalar accepted a null');
                } catch (\RuntimeException $error) {
                    self::assertSame('Null value returned for streamMissing', $error->getMessage());
                }
                foreach ([true, false, true] as $repeat) {
                    self::assertSame(['0'], iterator_to_array($mapper->streamValues('0', $repeat)));
                    self::assertSame(['new'], iterator_to_array($mapper->streamValues('new', $repeat)));
                }
                $client = $registry->get('default');
                $sql = 'SELECT :value AS value_one, 1 AS n UNION ALL SELECT NULL, 2 ORDER BY n';
                $first = $client->selectStream($sql, ['value' => 'one'], firstColumn: true);
                self::assertSame('one', $first->current());
                $nested = $client->selectStream($sql, ['value' => 'two']);
                self::assertSame('two', $nested->current()['value_one']);
                unset($nested);
                self::assertSame(['one', null], iterator_to_array($first));
                self::assertSame(['three', null], iterator_to_array(
                    $client->selectStream($sql, ['value' => 'three'], firstColumn: true)
                ));
                self::assertSame('four', $client->select($sql, ['value' => 'four'])[0]['value_one']);
                $stats = $client->statementCacheStats();
                self::assertSame($capacity === 0 ? 0 : 6, $stats['hits']);
            }
        }
    }

    public function testCrudWithPostgres(): void
    {
        $registry = ServerDatabase::registry('pgsql');
        $this->runCrud($registry);
        $this->assertStreamSurvivesNestedSelect($registry->get('default'));
    }

    public function testCrudWithMySql(): void
    {
        $registry = ServerDatabase::registry('mysql');
        $this->runCrud($registry);
        $this->assertStreamSurvivesNestedSelect($registry->get('default'));
    }

    public function testPostgresRollsBackMixedUpdatesOnConstraintFailure(): void
    {
        $registry = ServerDatabase::registry('pgsql');
        $this->assertMixedUpdatesAreAtomic($registry);
    }

    public function testMysqlRollsBackMixedUpdatesOnConstraintFailure(): void
    {
        $registry = ServerDatabase::registry('mysql');
        $this->assertMixedUpdatesAreAtomic($registry);
    }

    private function assertMixedUpdatesAreAtomic(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('CREATE TEMPORARY TABLE ' . self::TABLE
            . ' (id INTEGER PRIMARY KEY, email VARCHAR(100) UNIQUE, name VARCHAR(100))');
        $client->insert("INSERT INTO " . self::TABLE . " VALUES (1, 'a', 'One'), (2, 'b', 'Two')");
        $mappers = new MapperRegistry([User::class => fn(SessionContext $context) => $this->createMapper($registry, $context)]);
        $work = new UnitOfWork($mappers, $client->getTransactionManager());
        $mapper = $mappers->getMapper(User::class);
        $one = $mapper->getUser(1);
        $two = $mapper->getUser(2);
        $one->name = 'First';
        $two->name = 'Second';
        $two->email = 'a';
        $read = 'SELECT email, name FROM ' . self::TABLE . ' ORDER BY id';
        $before = $client->select($read);
        try {
            $work->flush();
            self::fail('The second update must violate the unique email constraint');
        } catch (\PDOException $e) {
            self::assertContains((string)$e->getCode(), ['23000', '23505']);
        }
        self::assertSame($before, $client->select($read));

        // Recompute from snapshots without relying on the failed queue or reloading either object.
        $work->clear();
        $two->email = 'c';
        $work->flush();
        self::assertSame([
            ['email' => 'a', 'name' => 'First'],
            ['email' => 'c', 'name' => 'Second'],
        ], $client->select($read));
    }

    public static function batchDrivers(): iterable
    {
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL or MariaDB' => ['mysql'];
    }

    /** @dataProvider batchDrivers */
    public function testDirectUpdateAndFlushUseTheDriverRowCountAndTheSameSavepoint(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        $client = $clients->get('default');
        $client->update('CREATE TEMPORARY TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY, email VARCHAR(50), name VARCHAR(50))');
        $client->insert("INSERT INTO " . self::TABLE . " VALUES (1, 'a', 'One')");
        $context = new SessionContext();
        $mapper = $this->createMapper($clients, $context);
        $tx = $client->getTransactionManager();
        $work = new UnitOfWork(new MapperRegistry([User::class => $mapper], $context), $tx);
        $user = $mapper->getUser(1);
        $snapshot = static fn() => $context->snapshotMap->get(User::class, '1');

        // PostgreSQL counts a matched row. The default MySQL client counts changed rows.
        $client->update("UPDATE " . self::TABLE . " SET name='Two' WHERE id=1");
        $user->name = 'Two';
        $mapper->updateUser($user, ['name' => true]);
        self::assertSame($driver === 'pgsql' ? 'Two' : 'One', $snapshot()['name']);
        $original = $snapshot();
        $writes = [];
        $client->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = $bindings;
            }
        });
        $tx->beginTransaction();
        $tx->beginTransaction();
        $user->name = 'Three';
        $user->email = 'b';
        $mapper->updateUser($user, ['name' => true]);
        self::assertSame(['email' => 'a', 'name' => 'Three'], $snapshot());
        $work->flush();
        self::assertSame(['email' => 'b', 'name' => 'Three'], $snapshot());
        self::assertTrue($tx->rollBack());
        self::assertSame($original, $snapshot());
        self::assertSame('Two', $this->createMapper($clients)->getUser(1)->name);

        $mapper->updateUser($user, ['email' => true, 'name' => true]);
        $work->flush();
        self::assertTrue($tx->commit());
        self::assertSame([
            ['user__name' => 'Three', 'user__id' => 1],
            ['user__email' => 'b', 'user__id' => 1],
            ['user__email' => 'b', 'user__name' => 'Three', 'user__id' => 1],
        ], $writes);
        self::assertSame($user, $context->identityMap->get(User::class, '1'));
        self::assertSame(['email' => 'b', 'name' => 'Three'], $snapshot());
        self::assertSame($snapshot(), $mapper->snapshotEntity($this->createMapper($clients)->getUser(1)));
    }

    /** @dataProvider batchDrivers */
    public function testQuotedInputAndRepeatedNameReachTheActualDriver(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        if ($driver === 'pgsql') {
            $target = SqlDialect::PgSql;
            $sql = <<<'SQL'
SELECT 'C:\' AS path, E'it\'s #{fake}' AS label, $tag$#{inside} -- '$tag$ AS marker,
    CAST(#{user.id} AS INTEGER) + CAST(#{user.id} AS INTEGER) AS total
SQL;
        } else {
            $target = $clients->get('default')->providerCapabilities()->dialect === SqlDialect::MariaDb ? SqlDialect::MariaDb : SqlDialect::MySql;
            $sql = <<<'SQL'
SELECT 'C:\\' AS path, 'it\'s #{fake}' AS label, '#{inside} -- ''' AS marker,
    #{user.id} + #{user.id} AS total # #{unused}
SQL;
        }
        $name = 'Quoted' . $target->name;
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\\Generated\\{$name}">
  <select id="read" resultType="array">{$sql}</select>
  <select id="portable" resultType="array">
    SELECT 'it''s #{fake}' AS label, CAST(#{value} AS CHAR(3)) AS path
  </select>
</mapper>
XML, dialect: $target);
        self::assertSame(['user__id' => 'user.id'], $mapping->statement('read')->sql->primary->bindings);
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$mapping], $clients, true));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $type = "Test\\Generated\\{$name}\\{$name}DataAccess";
        $access = new $type($clients);
        $row = $access->read((object)['id' => 7])[0];
        self::assertSame('C:\\', $row['path']);
        self::assertSame("it's #{fake}", $row['label']);
        self::assertSame("#{inside} -- '", $row['marker']);
        self::assertSame(14, (int)$row['total']);
        if ($driver === 'mysql') {
            // Only this test's connection is affected. Use a bound path in a non-default SQL mode.
            $clients->get('default')->update("SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'");
        }
        self::assertSame(['label' => "it's #{fake}", 'path' => 'C:\\'], $access->portable('C:\\')[0]);
    }

    /** @dataProvider batchDrivers */
    public function testQuoteInDialectCommentEndsAtNewline(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        if ($driver === 'pgsql') {
            $name = 'PgNote';
            $comment = '--note';
        } else {
            $name = 'MyNote';
            $comment = '#';
        }
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\\Generated\\{$name}">
  <select id="sum" resultType="array">
    SELECT 5 {$comment} don't consume the next line
    + #{value} AS total
  </select>
  <select id="twoComments" resultType="array">
    SELECT 5 {$comment} don't
    + #{value} AS total {$comment} don't
  </select>
</mapper>
XML);
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$mapping], $clients, true));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $type = "Test\\Generated\\{$name}\\{$name}DataAccess";
        $access = new $type($clients);
        self::assertSame(12, (int)$access->sum(7)[0]['total']);
        self::assertSame(12, (int)$access->twoComments(7)[0]['total']);
    }

    /** @dataProvider batchDrivers */
    public function testSqlPlanIsSharedByPreparationAndExecution(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        $client = $clients->get('default');
        $client->update('CREATE TEMPORARY TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, name TEXT NOT NULL)');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\SqlProbe">
  <select id="collision" resultType="array">SELECT #{user.id} AS one, #{user__id} AS two</select>
  <select id="dash" resultType="array">SELECT 5 --2 + #{p}</select>
  <select id="hash" resultType="array">SELECT 5 # 2 + #{p}</select>
  <select id="portable" resultType="array">SELECT 5 -- 2 + #{p}</select>
  <insert id="insertUser">
    INSERT INTO users (id, email, name) VALUES (#{user.id}, #{user.email}, #{user.name})
  </insert>
</mapper>
XML);
        self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$mapping], $clients, true));
        self::assertSame([], $client->select('SELECT * FROM users'));
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $access = new \Test\Generated\SqlProbe\SqlProbeDataAccess($clients);
        $calls = [];
        $client->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$calls): void {
            $calls[] = [trim($sql), $bind];
        });
        $user = (object)['id' => 7, 'email' => 'test@example.org', 'name' => 'Example'];
        self::assertSame(['one' => 7, 'two' => 8], array_map('intval', $access->collision($user, 8)[0]));
        $mysql = $driver === 'mysql';
        self::assertSame($mysql ? 17 : 5, (int)array_values($access->dash(10)[0])[0]);
        self::assertSame($mysql ? 5 : 9, (int)array_values($access->hash(10)[0])[0]);
        self::assertSame(5, (int)array_values($access->portable()[0])[0]);
        $access->insertUser($user);
        self::assertSame(['SELECT :user__id_1 AS one, :user__id AS two', ['user__id_1' => 7, 'user__id' => 8]], $calls[0]);
        self::assertSame($mysql ? ['SELECT 5 --2 + :p', ['p' => 10]] : ['SELECT 5', null], $calls[1]);
        self::assertSame($mysql ? ['SELECT 5', null] : ['SELECT 5 # 2 + :p', ['p' => 10]], $calls[2]);
        self::assertSame(['SELECT 5', null], $calls[3]);
        self::assertSame($mapping->statement('insertUser')->sql->primary->sql, $calls[4][0]);
        self::assertSame([(array)$user], $client->select('SELECT * FROM users'));
    }

    /** @dataProvider batchDrivers */
    public function testBulkConstraintFailureDoesNotLeakTheNextInsert(string $driver): void
    {
        $clients = ServerDatabase::registry($driver);
        $client = $clients->get('default');
        $client->update('CREATE TEMPORARY TABLE ' . self::TABLE
            . ' (id INTEGER PRIMARY KEY, email VARCHAR(100) UNIQUE, name VARCHAR(100))');
        $client->insert("INSERT INTO " . self::TABLE . " VALUES (1, 'a', 'One'), (2, 'b', 'Two')");
        $mapper = $this->createMapper($clients);
        $registry = new MapperRegistry([User::class => $mapper], $mapper->sessionContext());
        $work = new UnitOfWork($registry, $client->getTransactionManager());
        $target = $mapper->getUser(1);
        $queued = new User();
        $queued->id = 3;
        $queued->name = 'Three';
        $queued->email = 'c';
        try {
            $work->persistAll([$target], static function () use ($client, $work, $queued): void {
                $client->update("UPDATE " . self::TABLE . " SET name = 'changed' WHERE id = 1");
                $work->add($queued);
                $client->update("UPDATE " . self::TABLE . " SET email = 'a' WHERE id = 2");
            }, bulkThreshold: 1);
            self::fail('The duplicate email should have failed.');
        } catch (\PDOException $error) {
            self::assertContains((string)$error->getCode(), ['23505', '23000']);
        }
        self::assertSame(0, $client->getTransactionManager()->getLevel());
        self::assertSame(0, $work->pendingCount());
        $work->flush();
        self::assertSame(['One', 'Two'], array_column($client->select('SELECT name FROM ' . self::TABLE . ' ORDER BY id'), 'name'));
    }

    public function testPostgresRestoresVersionsOnConflict(): void
    {
        $registry = ServerDatabase::registry('pgsql');
        $this->assertVersionRollback($registry);
    }

    public function testMysqlRestoresVersionsOnConflict(): void
    {
        $registry = ServerDatabase::registry('mysql');
        $this->assertVersionRollback($registry);
    }

    private function assertVersionRollback(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('CREATE TEMPORARY TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(50), version INTEGER)');
        $client->insert("INSERT INTO users VALUES (1, 'One', 2), (2, 'Changed', 3)");
        $draft = (new MapperXmlParser())->parseDraft(file_get_contents(ProjectRoot::path('tests/fixtures/xml/examples/optimistic-lock-fields.xml')));
        $draft->mapper->setClassPrefix('VersionCheck');
        $mapping = (new MappingCompiler())->compileDraft($draft);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $registryClass = $mapping->mapper->getNamespace() . '\\VersionCheckRegistry';
        $context = new SessionContext();
        $mappers = new MapperRegistry([VersionedUser::class => $registryClass::create($registry, $context)], $context);
        $work = new UnitOfWork($mappers, $client->getTransactionManager());
        $first = new VersionedUser();
        $second = new VersionedUser();
        foreach ([1 => $first, 2 => $second] as $id => $entity) {
            MapperHelper::assignKey($entity, 'id', $id);
            MapperHelper::assignKey($entity, 'version', 2);
            MapperHelper::assignKey($entity, 'name', $id === 1 ? 'One' : 'Two');
            $work->snapshot($entity);
            MapperHelper::assignKey($entity, 'name', 'New');
            $work->markDirty($entity, ['name']);
        }
        $read = 'SELECT name, version FROM users ORDER BY id';
        $before = $client->select($read);
        try {
            $work->flush();
            self::fail('The second row must reject the stale version.');
        } catch (OptimisticLockException) {
            self::assertSame($before, $client->select($read));
        }
        self::assertSame(2, MapperHelper::readKey($first, 'version'));
        self::assertSame(2, MapperHelper::readKey($second, 'version'));
        self::assertSame(['name' => 'One', 'version' => 2], $mappers->getSnapshotMap()->get(VersionedUser::class, '1'));

        $work->clear();
        $work->markDirty($first);
        $work->flush();
        $rows = $client->select($read);
        self::assertSame('New', $rows[0]['name']);
        self::assertSame(3, (int)$rows[0]['version']);
        self::assertSame(3, MapperHelper::readKey($first, 'version'));
        self::assertSame($before[1], $rows[1]);

        MapperHelper::assignKey($second, 'version', 3);
        foreach ([$first, $second] as $entity) {
            $work->attach($entity);
            MapperHelper::assignKey($entity, 'name', 'Batched');
        }
        $work->markDirty($second, ['name']);
        self::assertSame(2, $work->persistAll([$first, $second, $second], flushEvery: 1));
        $rows = $client->select($read);
        self::assertSame(['Batched', 'Batched'], array_column($rows, 'name'));
        self::assertSame([4, 4], array_map('intval', array_column($rows, 'version')));
        self::assertSame(4, MapperHelper::readKey($second, 'version'));
    }

    public function testReplacedSecondTransactionStopsCommitOnFirstConnection(): void
    {
        $clients = new ClientRegistry();
        $clients->registerPdoPg('first', ServerDatabase::parameters('pgsql'));
        $clients->registerPdoMy('last', ServerDatabase::parameters('mysql'));
        foreach (['first', 'last'] as $alias) {
            $clients->get($alias)->update('CREATE TEMPORARY TABLE scope_probe (id INTEGER PRIMARY KEY)');
        }
        try {
            $clients->withTransaction(['first', 'last'], static function (array $db): void {
                $db['first']->insert('INSERT INTO scope_probe VALUES (1)');
                $tx = $db['last']->getTransactionManager();
                $tx->rollBack();
                $tx->beginTransaction();
                $db['last']->insert('INSERT INTO scope_probe VALUES (2)');
            });
            self::fail('The last transaction was replaced.');
        } catch (\RuntimeException $error) {
            self::assertInstanceOf(\LogicException::class, $error->getPrevious());
        }
        $first = $clients->get('first');
        $last = $clients->get('last');
        self::assertSame(0, $first->getTransactionManager()->getLevel());
        self::assertSame([], $first->select('SELECT id FROM scope_probe'));
        self::assertSame(1, $last->getTransactionManager()->getLevel());
        self::assertCount(1, $last->select('SELECT id FROM scope_probe WHERE id = 2'));
        self::assertTrue($last->getTransactionManager()->rollBack());
        self::assertSame([], $last->select('SELECT id FROM scope_probe'));
    }

    public function testAbortedSecondConnectionStopsCommitOnFirstConnection(): void
    {
        $clients = new ClientRegistry();
        $clients->registerPdoMy('first', ServerDatabase::parameters('mysql'));
        $clients->registerPdoPg('last', ServerDatabase::parameters('pgsql'));
        foreach (['first', 'last'] as $alias) {
            $clients->get($alias)->update('CREATE TEMPORARY TABLE commit_probe (id INTEGER PRIMARY KEY)');
        }
        $hooks = [];
        try {
            $clients->withTransaction(['first', 'last'], static function (array $db) use (&$hooks): void {
                foreach ($db as $name => $client) {
                    $client->getTransactionManager()->addAfterRollbackCallback(static function () use (&$hooks, $name): void {
                        $hooks[] = $name;
                    });
                    $client->insert('INSERT INTO commit_probe VALUES (1)');
                }
                try {
                    $db['last']->insert('INSERT INTO commit_probe VALUES (1)');
                } catch (\PDOException $error) {
                    self::assertSame('23505', $error->getCode());
                }
            });
            self::fail('The last transaction is already aborted.');
        } catch (\RuntimeException $error) {
            self::assertSame('23505', $error->getPrevious()?->getCode());
        }
        foreach (['first', 'last'] as $alias) {
            $client = $clients->get($alias);
            self::assertSame([], $client->select('SELECT * FROM commit_probe'), $alias);
            self::assertSame(0, $client->getTransactionManager()->getLevel());
        }
        self::assertSame(['last', 'first'], $hooks);
    }

    public function testResultCacheFollowsEachConnectionAndSavepoint(): void
    {
        $clients = new ClientRegistry();
        $clients->registerPdoPg('pg', ServerDatabase::parameters('pgsql'));
        $clients->registerPdoMy('my', ServerDatabase::parameters('mysql'));
        foreach (['pg', 'my'] as $alias) {
            $client = $clients->get($alias);
            $client->update('CREATE TEMPORARY TABLE cache_probe (id INTEGER PRIMARY KEY, label VARCHAR(32))');
            $client->insert('INSERT INTO cache_probe VALUES (1, :alias)', ['alias' => $alias]);
        }

        $xml = <<<'XML'
<mapper namespace="Test\E2E\CacheProbe" interface="Test\E2E\CacheProbeRepository">
  <select id="pgLabel" client="pg" cacheTtl="60" resultType="string">SELECT label FROM cache_probe WHERE id = #{id}</select>
  <select id="myLabel" client="my" cacheTtl="60" resultType="string">SELECT label FROM cache_probe WHERE id = #{id}</select>
  <update id="renamePg" client="pg">UPDATE cache_probe SET label = #{label} WHERE id = 1</update>
  <update id="renameMy" client="my">UPDATE cache_probe SET label = #{label} WHERE id = 1</update>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $cache = new ArrayL2CacheFactory(new RegionsConfiguration());
        $log = new StatisticsCacheLogger();
        $reader = CacheProbe\CacheProbeRegistry::create($clients, new SessionContext(), $cache, $log);
        $writer = CacheProbe\CacheProbeRegistry::create($clients, new SessionContext(), $cache);
        self::assertSame('pg', $reader->pgLabel(1));
        self::assertSame('my', $reader->myLabel(1));
        [$region] = $reader->queryCacheRegions();
        $revisions = $cache->getQueryRevisions();
        $original = $revisions->current($region);
        self::assertNotNull($original);

        $pg = $clients->get('pg')->getTransactionManager();
        $my = $clients->get('my')->getTransactionManager();
        $pg->beginTransaction();
        $my->beginTransaction();
        try {
            $writer->renamePg('pg-pending');
            $my->beginTransaction();
            $writer->renameMy('discarded');
            self::assertSame('pg-pending', $reader->pgLabel(1));
            self::assertSame('discarded', $reader->myLabel(1));
            $my->rollBack();
            self::assertSame('my', $reader->myLabel(1));
            $my->beginTransaction();
            $writer->renameMy('my-committed');
            $my->commit();
            self::assertSame(2, $log->summary()['puts']);
            $my->commit();
            // Both clients use this region. PostgreSQL still holds its reservation.
            self::assertNull($revisions->current($region));
            self::assertSame('my-committed', $reader->myLabel(1));
            self::assertSame('pg-pending', $reader->pgLabel(1));
            self::assertSame(2, $log->summary()['puts']);
        } finally {
            foreach ([$my, $pg] as $tx) {
                while ($tx->getLevel() > 0) {
                    $tx->rollBack();
                }
            }
        }
        $current = $revisions->current($region);
        self::assertNotNull($current);
        self::assertNotSame($original, $current);
        self::assertSame('pg', $reader->pgLabel(1));
        self::assertSame('my-committed', $reader->myLabel(1));
        self::assertSame(4, $log->summary()['puts']);
        self::assertSame(0, $log->summary()['hits']);
        self::assertSame('my-committed', $reader->myLabel(1));
        self::assertSame(1, $log->summary()['hits']);
        $writer->renamePg('pg-committed');
        self::assertSame('pg-committed', $reader->pgLabel(1));
    }

    public function testBothDatabasesRollBackWhenClientConnectionNamesMatch(): void
    {
        $pg = ServerDatabase::parameters('pgsql');
        $my = ServerDatabase::parameters('mysql');
        $registry = new ClientRegistry();
        $registry->registerPdoPg('pg', $pg);
        $registry->registerPdoMy('my', $my);
        foreach (['pg', 'my'] as $alias) {
            $registry->get($alias)->update('CREATE TEMPORARY TABLE tx_probe (id INTEGER PRIMARY KEY)');
        }

        try {
            $registry->withTransaction(['pg', 'my'], static function (array $clients): void {
                foreach ($clients as $client) {
                    $client->insert('INSERT INTO tx_probe VALUES (1)');
                }
                throw new \LogicException('cancel');
            });
            self::fail('Expected cancellation.');
        } catch (\LogicException $e) {
            self::assertSame('cancel', $e->getMessage());
        }
        foreach (['pg', 'my'] as $alias) {
            self::assertSame([], $registry->get($alias)->select('SELECT id FROM tx_probe'), $alias);
        }
    }

    private function assertStreamSurvivesNestedSelect(Client $client): void
    {
        $client->update('CREATE TEMPORARY TABLE stream_probe (id INTEGER PRIMARY KEY)');
        $client->insert('INSERT INTO stream_probe VALUES (1), (2), (3)');
        $sql = 'SELECT id FROM stream_probe WHERE id >= :id ORDER BY id';
        $ids = [];
        foreach ($client->selectStream($sql, ['id' => 1]) as $row) {
            $ids[] = (int)$row['id'];
            if (count($ids) === 1) {
                self::assertSame(3, (int)$client->select($sql, ['id' => 3])[0]['id']);
            }
        }
        self::assertSame([1, 2, 3], $ids);
    }

    private function runCrud(ClientRegistry $registry): void
    {
        $this->resetTable($registry);

        $mapper = $this->createMapper($registry);
        $user = $this->makeUser(1, 'first@example.com', 'first');
        $mapper->insertUser($user);

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(1);
        $this->assertSame(1, $found->id);
        $this->assertSame('first@example.com', $found->email);
        $this->assertSame('first', $found->name);

        $user->email = 'second@example.com';
        $user->name = 'second';
        $mapper = $this->createMapper($registry);
        $mapper->updateUser($user, ['email' => true, 'name' => true]);

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(1);
        $this->assertSame('second@example.com', $found->email);
        $this->assertSame('second', $found->name);

        $mapper->deleteUser(1);
        $mapper = $this->createMapper($registry);
        $this->assertUserMissing($mapper, 1);

        $this->resetTable($registry);

        $uow = $this->createUnitOfWork($registry);
        $uowUser = $this->makeUser(2, 'uow@example.com', 'uow');
        $uow->add($uowUser);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(2);
        $this->assertSame('uow@example.com', $found->email);
        $this->assertSame('uow', $found->name);

        $uowUser->email = 'uow-updated@example.com';
        $uowUser->name = 'uow';
        $uow->persist($uowUser);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(2);
        $this->assertSame('uow-updated@example.com', $found->email);
        $this->assertSame('uow', $found->name);

        $uowUser->email = 'uow-deferred@example.com';
        $uowUser->name = 'uow-updated';
        $uow->markDirty($uowUser, ['name']);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(2);
        $this->assertSame('uow-updated@example.com', $found->email);
        $this->assertSame('uow-updated', $found->name);

        $uow->markDirty($uowUser);
        $uow->flush();
        $found = $this->createMapper($registry)->getUser(2);
        $this->assertSame('uow-deferred@example.com', $found->email);
        $this->assertSame('uow-updated', $found->name);

        $uow->remove($uowUser);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $this->assertUserMissing($mapper, 2);
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY, email VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL)'
        );
    }

    private function createMapper(ClientRegistry $registry, SessionContext $context = new SessionContext()): object
    {
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user.xml')
        );
        return $registryClass::create($registry, $context);
    }

    private function createUnitOfWork(ClientRegistry $registry): UnitOfWork
    {
        $mapperRegistry = new MapperRegistry([
            User::class => fn(SessionContext $context) => $this->createMapper($registry, $context),
        ]);

        $client = $registry->get('default');

        return new UnitOfWork(
            $mapperRegistry,
            $client->getTransactionManager()
        );
    }

    private function makeUser(int $id, string $email, string $name): User
    {
        $user = new User();
        $user->id = $id;
        $user->email = $email;
        $user->name = $name;
        return $user;
    }

    private function assertUserMissing(object $mapper, int $id): void
    {
        try {
            $mapper->getUser($id);
            $this->fail('Expected missing user to throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No rows returned', $e->getMessage());
        }
    }
}

interface LocalTags
{
    public function put(int $org, int $id, string $slug, string $note): bool;
    public function keep(int $org, int $id, string $slug, string $note): bool;
}

interface UpsertNotes
{
    public function savePg(int $id, string $title): int;
    public function keepPg(int $id, string $title): ?int;
    public function saveMy(int $id, string $title): void;
    public function keepMy(int $id, string $title): void;
}

interface PgKeyWriter
{
    public function implicit(string $label): int;
    public function explicit(string $label): int;
}

final class BinaryAsset
{
    public int $id;
    public string $name;
    public mixed $content;
}

interface BinaryProbeRepository
{
    public function bytes(): array;
    public function asset(int $id): ?BinaryAsset;
}

interface CacheProbeRepository
{
    public function pgLabel(int $id): string;
    public function myLabel(int $id): string;
    public function renamePg(string $label): int;
    public function renameMy(string $label): int;
}
