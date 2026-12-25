<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\PdoClient;
use Archetype\Schema\SchemaExporter;
use Archetype\Tool\SchemaMigration;
use Archetype\Tool\SchemaMigrationExecutor;
use Archetype\Tool\SchemaMigrationHistory;
use Archetype\Tool\SchemaMigrationLog;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Test\Support\SchemaDatabase;

final class DbE2eSchemaMigrationTest extends TestCase
{
    use SchemaDatabase;

    /** @dataProvider databaseDrivers */
    public function testFailureInTheMiddleOfDdl(string $db, string $driver): void
    {
        $client = $this->client($db);
        $observer = $this->client($db);
        $table = 'archetype_stop_' . bin2hex(random_bytes(6));
        $client->update("CREATE TABLE {$table} (id int, bb int)");
        $migration = new SchemaMigration(new SchemaOptions('apply', retryAttempts: 2), $driver, [
            "ALTER TABLE {$table} ADD COLUMN aa int",
            "ALTER TABLE {$table} ADD COLUMN bb int",
            "ALTER TABLE {$table} ADD COLUMN cc int",
        ]);
        $executed = [];
        $client->setLogger(static function (string $kind, string $query) use (&$executed, $migration): void {
            if (in_array($query, $migration->statements, true)) {
                $executed[] = $query;
            }
        });
        $lookup = 'SELECT status, error, finished_at FROM schema_migrations WHERE migration_id = :id';
        $key = ['id' => $migration->id];
        try {
            $error = $this->expectFailure($client, $migration);
            self::assertInstanceOf(\PDOException::class, $error->getPrevious());
            self::assertSame(array_slice($migration->statements, 0, 2), $executed);
            $row = $observer->select($lookup, $key)[0];
            self::assertSame('failed', $row['status']);
            self::assertSame($error->getPrevious()->getMessage(), $row['error']);
            self::assertNotNull($row['finished_at']);
            $schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
            $columns = $observer->select(
                "SELECT column_name AS name FROM information_schema.columns
                 WHERE table_schema = {$schema} AND table_name = :table ORDER BY ordinal_position",
                ['table' => $table]
            );
            self::assertSame($driver === 'pgsql' ? ['id', 'bb'] : ['id', 'bb', 'aa'], array_column($columns, 'name'));

            // Reconcile partial DDL before an explicit new apply.
            if ($driver === 'mysql') {
                $client->update("ALTER TABLE {$table} DROP COLUMN aa");
            }
            $client->update("ALTER TABLE {$table} DROP COLUMN bb");
            $executor = new SchemaMigrationExecutor($client);
            self::assertSame(1, $executor->execute($migration)['attempts']);
            self::assertSame([], $observer->select("SELECT aa, bb, cc FROM {$table}"));
            $row = $observer->select($lookup, $key)[0];
            self::assertSame('success', $row['status']);
            self::assertNull($row['error']);
            $calls = [];
            $client->setLogger(static function (string $kind) use (&$calls): void {
                $calls[] = $kind;
            });
            self::assertNull($executor->execute($migration));
            self::assertSame(['select', 'select'], $calls, 'A skip needs only column metadata and the existing status.');
            self::assertSame(0, $client->getTransactionManager()->getLevel());
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', $key);
        }
    }

    public function testPostgresRetriesSerializationOnlyAfterRollingBackDdl(): void
    {
        $client = $this->client('pg');
        $table = 'archetype_retry_' . bin2hex(random_bytes(6));
        $client->update("CREATE TEMP SEQUENCE {$table}_attempt");
        $migration = new SchemaMigration(new SchemaOptions('apply', retryAttempts: 1, retryBaseDelayMs: 0), 'pgsql', [
            "CREATE TABLE {$table} (id int)",
            "DO $$ BEGIN
                IF nextval('{$table}_attempt') = 1 THEN
                    RAISE EXCEPTION 'retry once' USING ERRCODE = '40001';
                END IF;
             END $$",
        ]);
        try {
            $result = (new SchemaMigrationExecutor($client))->execute($migration);
            self::assertSame(2, $result['attempts']);
            self::assertSame(0, $client->getTransactionManager()->getLevel());
            self::assertSame(2, (int)$client->select("SELECT last_value FROM {$table}_attempt")[0]['last_value']);
            $observer = $this->client('pg');
            self::assertSame([], $observer->select("SELECT id FROM {$table}"));
            self::assertSame([['status' => 'success', 'error' => null]], $observer->select(
                'SELECT status, error FROM schema_migrations WHERE migration_id = :id',
                ['id' => $migration->id]
            ));
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $migration->id]);
        }
    }

    public function testPostgresDeferredErrorAtCommitRollsBackDdlAndRecordsTheFailure(): void
    {
        $client = $this->client('pg');
        $table = 'archetype_commit_' . bin2hex(random_bytes(6));
        $migration = new SchemaMigration(new SchemaOptions('apply', retryAttempts: 1), 'pgsql', [
            "CREATE TABLE {$table} (id int UNIQUE DEFERRABLE INITIALLY DEFERRED)",
            "INSERT INTO {$table} VALUES (1), (1)",
        ]);
        try {
            $error = $this->expectFailure($client, $migration);
            self::assertSame('23505', (string)$error->getPrevious()->getCode());
            $observer = $this->client('pg');
            self::assertNull($observer->select("SELECT to_regclass('{$table}') AS name")[0]['name']);
            self::assertSame([['status' => 'failed', 'error' => $error->getPrevious()->getMessage()]], $observer->select(
                'SELECT status, error FROM schema_migrations WHERE migration_id = :id',
                ['id' => $migration->id]
            ));
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $migration->id]);
        }
    }

    public function testPostgresLosingTheTransactionRequiresAnExplicitDecision(): void
    {
        $client = $this->client('pg');
        $table = 'archetype_lost_' . bin2hex(random_bytes(6));
        $migration = new SchemaMigration(new SchemaOptions('apply', retryAttempts: 1), 'pgsql', [
            "CREATE TABLE {$table} (id int)",
            "ALTER TABLE {$table} ADD COLUMN value int",
        ]);
        // Simulate the server closing the physical transaction outside the executor's scope.
        $client->setLogger(static function (string $kind, string $query) use ($client, $migration): void {
            if ($query === $migration->statements[0]) {
                $client->update('ROLLBACK');
            }
        });
        try {
            $error = $this->expectFailure($client, $migration);
            $client->setLogger(null);
            self::assertStringContainsString('rollback not confirmed', $error->getMessage());
            $observer = $this->client('pg');
            self::assertNull($observer->select("SELECT to_regclass('{$table}') AS name")[0]['name']);
            $row = $observer->select('SELECT status, error FROM schema_migrations WHERE migration_id = :id', ['id' => $migration->id])[0];
            self::assertSame('unknown', $row['status']);
            self::assertStringContainsString('rollback not confirmed', $row['error']);
            self::assertStringContainsString('--force', $this->expectFailure($client, $migration)->getMessage());
            self::assertNull($observer->select("SELECT to_regclass('{$table}') AS name")[0]['name']);
        } finally {
            $client->setLogger(null);
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $migration->id]);
        }
    }

    public function testLegacyHistoryRejectingSuccessDoesNotUndoOrReplayCommittedSql(): void
    {
        $client = $this->client('pg');
        $schema = 'archetype_legacy_' . bin2hex(random_bytes(6));
        $client->update("CREATE SCHEMA {$schema}");
        try {
            $client->update("SET search_path TO {$schema}");
            $client->update("CREATE TABLE schema_migrations (
                migration_id text, direction text, statements_count int, applied_at timestamp,
                status text CONSTRAINT no_success CHECK (status <> 'success'), PRIMARY KEY (migration_id, direction)
            )");
            $statements = ['CREATE TABLE IF NOT EXISTS target (id int)', 'INSERT INTO target VALUES (1)'];
            $migration = new SchemaMigration(new SchemaOptions('apply', retryAttempts: 2), 'pgsql', $statements);
            $error = $this->expectFailure($client, $migration);
            self::assertStringContainsString('history', $error->getMessage());
            self::assertSame('23514', (string)$error->getPrevious()->getCode());
            $observer = $this->client('pg');
            $entry = SchemaMigrationHistory::inspect($observer, 'pgsql', $schema)->status(1)['rows'][0];
            self::assertSame('running', $entry['status']);
            self::assertSame($migration->id, $entry['checksum']);
            self::assertNull($entry['finishedAt']);
            self::assertStringContainsString('--force', $this->expectFailure($client, $migration)->getMessage());
            self::assertCount(1, $observer->select("SELECT id FROM {$schema}.target"));

            $client->update('ALTER TABLE schema_migrations DROP CONSTRAINT no_success');
            $client->update('DELETE FROM target');
            $forced = new SchemaMigration(new SchemaOptions('apply', force: true), 'pgsql', $statements);
            self::assertSame(1, (new SchemaMigrationExecutor($client))->execute($forced)['attempts']);
            self::assertCount(1, $observer->select("SELECT id FROM {$schema}.target"));
            self::assertSame('success', SchemaMigrationHistory::inspect($observer, 'pgsql', $schema)->status(1)['rows'][0]['status']);
        } finally {
            $client->update("DROP SCHEMA {$schema} CASCADE");
        }
    }

    public function testLegacySuccessCanBeReversedWithoutLosingTheOriginalHistory(): void
    {
        $client = $this->client('pg');
        $schema = 'archetype_history_' . bin2hex(random_bytes(6));
        $client->update("CREATE SCHEMA {$schema}");
        try {
            $client->update("SET search_path TO {$schema}");
            $client->update('CREATE TABLE schema_migrations (
                migration_id text, direction text, statements_count int, applied_at timestamp,
                PRIMARY KEY (migration_id, direction)
            )');
            $create = ['CREATE TABLE target (id int)'];
            $drop = ['DROP TABLE target'];
            $up = new SchemaMigration(new SchemaOptions('apply'), 'pgsql', $create, $drop);
            $down = new SchemaMigration(new SchemaOptions('apply', rollback: true), 'pgsql', $drop, $create);
            $client->update($create[0]);
            $client->insert("INSERT INTO schema_migrations VALUES (:id, 'up', 1, CURRENT_TIMESTAMP)", ['id' => $up->id]);
            $executor = new SchemaMigrationExecutor($client);
            self::assertNull($executor->execute($up));
            self::assertSame('success', $executor->execute($down)['status']);
            $rows = $client->select('SELECT direction, status, success_id, reverses_id FROM schema_migrations ORDER BY direction');
            self::assertSame(['down', 'up'], array_column($rows, 'direction'));
            self::assertSame(['success', 'success'], array_column($rows, 'status'));
            self::assertSame($up->id, $rows[0]['reverses_id']);
            self::assertNull($rows[1]['success_id']);
            self::assertNull($executor->execute($down));
            self::assertSame('success', $executor->execute($up)['status']);
            self::assertSame([], $client->select('SELECT id FROM target'));
            self::assertNull($executor->execute($up));
        } finally {
            $client->update("DROP SCHEMA {$schema} CASCADE");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testFailedForcedRollbackDoesNotEraseTheLastSuccessfulRollback(string $db, string $driver): void
    {
        $client = $this->client($db);
        $table = 'archetype_last_success_' . bin2hex(random_bytes(6));
        $create = ["CREATE TABLE {$table} (id int)"];
        $drop = ["DROP TABLE {$table}"];
        $up = new SchemaMigration(new SchemaOptions('apply'), $driver, $create, $drop);
        $down = new SchemaMigration(new SchemaOptions('apply', rollback: true), $driver, $drop, $create);
        $forced = new SchemaMigration(new SchemaOptions('apply', rollback: true, force: true), $driver, $drop, $create);
        $executor = new SchemaMigrationExecutor($client);
        try {
            $executor->execute($up);
            $executor->execute($down);
            $this->expectFailure($client, $forced);
            self::assertSame('success', $executor->execute($up)['status'] ?? null);
            self::assertSame([], $client->select("SELECT id FROM {$table}"));
            self::assertNull($executor->execute($up));
            self::assertSame('success', $executor->execute($down)['status']);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id IN (:a, :b)', ['a' => $up->id, 'b' => $down->id]);
        }
    }

    /** @dataProvider databaseDrivers */
    public function testStaleSuccessCannotBeClaimedAfterAnotherApply(string $db, string $driver): void
    {
        $client = $this->client($db);
        $other = $this->client($db);
        $table = 'archetype_claim_' . bin2hex(random_bytes(6));
        $create = ["CREATE TABLE {$table} (id int)"];
        $drop = ["DROP TABLE {$table}"];
        $up = new SchemaMigration(new SchemaOptions('apply'), $driver, $create, $drop);
        $down = new SchemaMigration(new SchemaOptions('apply', rollback: true), $driver, $drop, $create);
        $executor = new SchemaMigrationExecutor($client);
        try {
            $executor->execute($up);
            $executor->execute($down);
            $pending = SchemaMigrationLog::prepare($other, $up);
            self::assertNotNull($pending);
            self::assertSame('success', $executor->execute($up)['status']);
            try {
                $pending->start(false);
                self::fail('A second writer must observe the new success before it can run DDL.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('history changed', $error->getMessage());
            }
            self::assertNull($executor->execute($up));
            self::assertSame([], $other->select("SELECT id FROM {$table}"));
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id IN (:a, :b)', ['a' => $up->id, 'b' => $down->id]);
        }
    }

    public function testMySqlForcedRestartCannotClaimANewerRunningAttempt(): void
    {
        $client = $this->client('mysql');
        $table = 'archetype_restart_' . bin2hex(random_bytes(6));
        $forced = new SchemaMigration(new SchemaOptions('apply', force: true), 'mysql', [
            "CREATE TABLE IF NOT EXISTS {$table} (id int)",
        ]);
        try {
            SchemaMigrationLog::prepare($client, $forced)->start(false);
            $stale = SchemaMigrationLog::prepare($this->client('mysql'), $forced);
            // Another worker completes the interrupted run, then starts a new one.
            (new SchemaMigrationExecutor($client))->execute($forced);
            $latest = SchemaMigrationLog::prepare($client, $forced);
            $latest->start(false);
            try {
                $stale->start(false);
                self::fail('Zero changed rows cannot confirm a restart after an intervening success.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('history changed', $error->getMessage());
            }
            $latest->finish('failed', 'stopped before DDL');
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
            $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $forced->id]);
        }
    }

    public function testPostgresHistoryBootstrapPreservesTheExportedSnapshot(): void
    {
        $client = $this->client('pg');
        $schema = 'archetype_bootstrap_' . bin2hex(random_bytes(6));
        $client->update("CREATE SCHEMA {$schema}");
        try {
            $client->update("SET search_path TO {$schema}");
            $migration = new SchemaMigration(new SchemaOptions('apply'), 'pgsql', ['CREATE TABLE target (id int)']);
            (new SchemaMigrationExecutor($client))->execute($migration);
            $snapshot = (new SchemaExporter())->export($client, $schema);
            $columns = $snapshot['tables']['schema_migrations']['columns'];
            self::assertSame([
                'id', 'migration_id', 'direction', 'checksum', 'status', 'statements_count',
                'started_at', 'finished_at', 'error', 'actor', 'success_id', 'reverses_id', 'applied_at',
            ], array_keys($columns));
            self::assertSame('now()', $columns['applied_at']['default']);
        } finally {
            $client->update("DROP SCHEMA {$schema} CASCADE");
        }
    }

    private function expectFailure(PdoClient $client, SchemaMigration $migration): ToolException
    {
        try {
            (new SchemaMigrationExecutor($client))->execute($migration);
            self::fail('Expected schema execution to fail');
        } catch (ToolException $failure) {
            self::assertSame(ToolException::EXIT_DB, $failure->exitCode());
            self::assertSame(0, $client->getTransactionManager()->getLevel());
            return $failure;
        }
    }
}
