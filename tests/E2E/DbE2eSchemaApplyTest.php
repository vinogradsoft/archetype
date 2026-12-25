<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Cli\SchemaCommand;
use Archetype\Schema\SchemaDiffer;
use Archetype\Schema\SchemaExporter;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Test\Support\ProjectRoot;
use Test\Support\SchemaDatabase;
use Test\Support\SchemaFixtures;
use Test\Support\ServerDatabase;

final class DbE2eSchemaApplyTest extends TestCase
{
    use SchemaDatabase;
    use SchemaFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        ServerDatabase::assertNoSchemaOverrides();
    }

    /** @dataProvider databaseDrivers */
    public function testPlanFromDatabaseInheritsTheCurrentSchema(string $db, string $driver): void
    {
        $client = $this->client($db);
        $current = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $schema = $client->select("SELECT {$current} AS selected_name")[0]['selected_name'];
        $table = 'archetype_e2e_export_' . bin2hex(random_bytes(6));
        $quoted = $this->quoteIdent($driver, $table);
        $index = $table . '_body';
        $fk = $table . '_fk';
        $path = $this->writeFile();
        $tool = new SchemaTool();
        $client->update("CREATE TABLE {$quoted} (
            id integer NOT NULL PRIMARY KEY, body varchar(30) NOT NULL, parent_id integer,
            CONSTRAINT {$fk} FOREIGN KEY (parent_id) REFERENCES {$quoted} (id)
        )");
        try {
            $client->update("CREATE UNIQUE INDEX {$index} ON {$quoted} (body)");
            $tool->execute(new SchemaOptions(action: 'export', db: $db, out: $path));
            $snapshot = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($schema, $snapshot['schema']);
            self::assertArrayHasKey($table, $snapshot['tables']);
            self::assertArrayHasKey('id', $snapshot['tables'][$table]['columns']);
            self::assertSame(['id'], $snapshot['tables'][$table]['primaryKey']);
            self::assertSame(['body'], $snapshot['tables'][$table]['indexes'][$index]['columns']);
            self::assertTrue($snapshot['tables'][$table]['indexes'][$index]['unique']);
            self::assertSame(['parent_id'], $snapshot['tables'][$table]['foreignKeys'][$fk]['columns']);
            self::assertSame(['id'], $snapshot['tables'][$table]['foreignKeys'][$fk]['refColumns']);

            $command = new CommandTester(new SchemaCommand());
            self::assertSame(0, $command->execute(['action' => 'export', '--db' => $db, '--out' => $path, '--pretty' => true]));
            self::assertSame("Exported schema to {$path}\n", $command->getDisplay(true));
            self::assertSame($snapshot, json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR));

            $result = $tool->execute(new SchemaOptions(action: 'plan', db: $db, from: 'db', to: $path, json: true));
            $migration = $result->plan['migration'];
            self::assertSame($driver, $migration['driver']);
            self::assertSame($schema, $migration['schema']);
            self::assertSame([], $migration['up']['statements']);
            self::assertSame([], $migration['down']['statements']);

            // A dry run still reads the live source, but must leave its table intact.
            unset($snapshot['tables'][$table]);
            file_put_contents($path, json_encode($snapshot, JSON_THROW_ON_ERROR));
            self::assertSame(0, $command->execute([
                'action' => 'apply', '--db' => $db, '--from' => 'db', '--to' => $path,
                '--allow-manual' => true, '--dry-run' => true, '--json' => true,
            ]));
            $preview = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertContains("DROP TABLE IF EXISTS {$quoted}", $preview['sqlDiff']['up']['statements']);
            self::assertSame(0, $preview['apply']['policy']['attempts']);
            self::assertFalse($preview['apply']['historyRecorded']);
            self::assertSame([], $client->select("SELECT id FROM {$quoted}"));
        } finally {
            unlink($path);
            $client->update("DROP TABLE IF EXISTS {$quoted}");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testStatusMissingHistoryDoesNotCreateATable(string $db, string $driver): void
    {
        $client = $this->client($db);
        $schema = 'archetype_empty_' . bin2hex(random_bytes(6));
        $status = (new SchemaTool())->execute(new SchemaOptions('status', db: $db, schema: $schema, statusLimit: 1))->status;
        self::assertSame([
            'driver' => $driver, 'schema' => $schema, 'tableExists' => false, 'limit' => 1,
            'summary' => ['total' => 0, 'success' => 0, 'failed' => 0, 'running' => 0, 'other' => 0, 'lastAppliedAt' => null],
            'rows' => [],
        ], $status);
        $command = new CommandTester(new SchemaCommand());
        $args = ['action' => 'status', '--db' => $db, '--schema' => $schema, '--limit' => 1];
        self::assertSame(0, $command->execute($args));
        self::assertSame("Schema status: driver={$driver} table=missing limit=1\nNo schema_migrations table found.\n", $command->getDisplay(true));
        self::assertSame(0, $command->execute($args + ['--json' => true]));
        self::assertSame($status, json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame([], $client->select(
            "SELECT 1 FROM information_schema.tables WHERE table_schema = :schema AND table_name = 'schema_migrations'",
            ['schema' => $schema]
        ));
    }

    public function testStatusReadsOnlyTheSelectedSchemaAndSupportsPartialHistory(): void
    {
        $client = $this->client('pg');
        $schema = 'Tenant "A" ' . bin2hex(random_bytes(6));
        $name = $this->quoteIdent('pgsql', $schema);
        $client->update("CREATE SCHEMA {$name}");
        try {
            $table = "{$name}.schema_migrations";
            $client->update("CREATE TABLE {$table} (migration_id text, direction text, status text, applied_at timestamp)");
            $command = new CommandTester(new SchemaCommand());
            $args = ['action' => 'status', '--db' => 'pg', '--schema' => $schema, '--limit' => 1];
            self::assertSame(0, $command->execute($args));
            self::assertStringContainsString('No migration history entries.', $command->getDisplay());
            $client->update("INSERT INTO {$table} VALUES
                ('a', 'down', 'running', NULL),
                ('b', 'up', 'success', '2026-08-01'),
                ('c', 'up', 'failed', '2026-08-02'),
                ('b', 'down', 'custom', '2026-08-02')");
            self::assertSame(0, $command->execute($args + ['--json' => true]));
            $limited = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($schema, $limited['schema']);
            self::assertSame(['c'], array_column($limited['rows'], 'migrationId'));
            self::assertSame(1, $limited['summary']['failed']);
            self::assertSame(0, $limited['summary']['success']);
            self::assertSame('2026-08-02 00:00:00', $limited['summary']['lastAppliedAt']);
            self::assertSame(0, $command->execute($args));
            self::assertStringContainsString('[FAILED] UP migration=c statements=0 actor=- appliedAt=2026-08-02 00:00:00', $command->getDisplay());
            $all = (new SchemaTool())->execute(new SchemaOptions('status', db: 'pg', schema: $schema))->status;
            self::assertSame(['failed', 'custom', 'success', 'running'], array_column($all['rows'], 'status'));
            self::assertSame(['total' => 4, 'success' => 1, 'failed' => 1, 'running' => 1, 'other' => 1,
                'lastAppliedAt' => '2026-08-02 00:00:00'], $all['summary']);
            self::assertNull($all['rows'][0]['actor']);
            self::assertNull($all['rows'][0]['error']);

            $id = "ветер<info>тест</info>\nитог\u{2028}";
            $client->update("UPDATE {$table} SET migration_id = :id WHERE migration_id = 'c'", ['id' => $id]);
            self::assertSame(0, $command->execute($args, ['decorated' => true]));
            self::assertStringContainsString('migration=ветер<info>тест</info>\nитог\u2028 statements=0', $command->getDisplay());
            self::assertSame(0, $command->execute($args + ['--json' => true]));
            self::assertSame($id, json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['rows'][0]['migrationId']);
        } finally {
            $client->update("DROP SCHEMA {$name} CASCADE");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testHookFailuresRespectTheCommitBoundary(string $db, string $driver): void
    {
        $client = $this->client($db);
        $name = 'archetype_hook_' . bin2hex(random_bytes(6));
        $from = $this->writeSnapshot(['driver' => $driver, 'tables' => []]);
        $to = $this->writeSnapshot(['tables' => [$name => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]]]]);
        $report = $from . '.report';
        $payload = $this->writeFile();
        $hook = $this->writeHookScript("#!/bin/sh\ncat > " . escapeshellarg($payload) . "\nexit 7\n");
        $tool = new SchemaTool();
        $status = new SchemaOptions('status', db: $db);
        $before = $tool->execute($status)->status;
        $command = new CommandTester(new SchemaCommand());
        $args = ['action' => 'apply', '--db' => $db, '--from' => $from, '--to' => $to, '--report-out' => $report, '--json' => true];
        $id = $tool->execute(new SchemaOptions('apply', db: $db, from: $from, to: $to, dryRun: true))->applyInfo['migrationId'];
        try {
            self::assertSame(41, $command->execute($args + ['--pre-hook' => [$hook], '--post-hook' => [$hook]]));
            $pre = json_decode(file_get_contents($payload), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('pre', $pre['stage']);
            self::assertSame($id, $pre['migrationId']);
            self::assertFileDoesNotExist($report);
            self::assertSame(41, $command->execute($args + ['--post-hook' => [$hook], '--dry-run' => true]));
            self::assertStringNotContainsString('recorded as', $command->getDisplay());
            self::assertFalse(json_decode(file_get_contents($payload), true, flags: JSON_THROW_ON_ERROR)['historyRecorded']);
            self::assertFileDoesNotExist($report);
            self::assertSame($before, $tool->execute($status)->status);
            $schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
            self::assertSame([], $client->select(
                "SELECT 1 FROM information_schema.tables WHERE table_schema = {$schema} AND table_name = :name",
                ['name' => $name]
            ));

            self::assertSame(41, $command->execute($args + ['--post-hook' => [$hook]]));
            self::assertStringContainsString("Migration {$id} recorded as success", $command->getDisplay());
            $post = json_decode(file_get_contents($payload), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('post', $post['stage']);
            self::assertTrue($post['applied']);
            self::assertTrue($post['historyRecorded']);
            self::assertFileDoesNotExist($report);
            self::assertSame([], $client->select("SELECT id FROM {$name}"));
            self::assertSame([['status' => 'success']], $client->select(
                'SELECT status FROM schema_migrations WHERE migration_id = :id', ['id' => $id]
            ));
            self::assertSame(41, $command->execute($args + ['--post-hook' => [$hook]]));
            self::assertStringContainsString("Migration {$id} already recorded as success, skipped", $command->getDisplay());
            $duplicate = json_decode(file_get_contents($payload), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($duplicate['skipped']);
            self::assertFalse($duplicate['historyRecorded']);
            self::assertFileDoesNotExist($report);
            self::assertSame(0, $command->execute($args));
            $retry = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR)['apply'];
            self::assertTrue($retry['skipped']);
            self::assertSame(0, $retry['policy']['attempts']);
        } finally {
            if (is_file($report)) {
                unlink($report);
            }
            $client->update("DROP TABLE IF EXISTS {$name}");
            if ($tool->execute($status)->status['tableExists']) {
                $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $id]);
            }
        }
    }

    /** @dataProvider databaseDrivers */
    public function testStrictHookChecksPrecedeDdlAndRespectRecordedMigrations(string $db, string $driver): void
    {
        $client = $this->client($db);
        $name = 'strict_hook_' . bin2hex(random_bytes(6));
        $from = $this->writeSnapshot(['driver' => $driver, 'tables' => []]);
        $to = $this->writeSnapshot(['tables' => [$name => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]]]]);
        $root = ProjectRoot::path('var/' . $name);
        $pre = $root . '/pre.sh';
        $post = $root . '/post.sh';
        $ran = $root . '/ran';
        $status = new SchemaOptions('status', db: $db);
        $tool = new SchemaTool();
        $before = $tool->execute($status)->status;
        $id = $tool->execute(new SchemaOptions('apply', db: $db, from: $from, to: $to, dryRun: true))->applyInfo['migrationId'];
        $command = new CommandTester(new SchemaCommand());
        $args = [
            'action' => 'apply', '--db' => $db, '--from' => $from, '--to' => $to, '--json' => true,
            '--hook-policy' => 'repo-strict', '--pre-hook' => [$pre], '--post-hook' => [$post],
        ];

        self::assertTrue(mkdir($root, 0700, true));
        try {
            file_put_contents($post, "#!/bin/sh\necho post >> " . escapeshellarg($ran) . "\n");
            file_put_contents($pre, "#!/bin/sh\nset -e\necho pre >> " . escapeshellarg($ran) . "\nchmod 0770 " . escapeshellarg($post) . "\n");
            self::assertTrue(chmod($pre, 0700));
            self::assertTrue(chmod($post, 0770));
            // Even a rejected post hook must stop the whole migration at initial validation.
            self::assertSame(2, $command->execute($args));
            self::assertStringContainsString('group-writable', $command->getDisplay());
            self::assertFileDoesNotExist($ran);
            self::assertSame($before, $tool->execute($status)->status);
            $schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
            self::assertSame([], $client->select(
                "SELECT 1 FROM information_schema.tables WHERE table_schema = {$schema} AND table_name = :name",
                ['name' => $name]
            ));

            // The valid pre hook changes only post's mode. The second check must refuse it.
            self::assertTrue(chmod($post, 0700));
            self::assertSame(41, $command->execute($args));
            $error = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['error'];
            self::assertStringContainsString('group-writable', $error['message']);
            self::assertStringContainsString("Migration {$id} recorded as success", $error['message']);
            self::assertSame("pre\n", file_get_contents($ran));
            self::assertSame([], $client->select("SELECT id FROM {$name}"));
            self::assertSame([['status' => 'success']], $client->select(
                'SELECT status FROM schema_migrations WHERE migration_id = :id', ['id' => $id]
            ));
            $retry = $tool->execute(new SchemaOptions('apply', db: $db, from: $from, to: $to));
            self::assertTrue($retry->skipped);
            self::assertSame(0, $retry->applyInfo['policy']['attempts']);
        } finally {
            foreach ([$pre, $post, $ran] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
            $client->update("DROP TABLE IF EXISTS {$name}");
            if ($tool->execute($status)->status['tableExists']) {
                $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $id]);
            }
        }
    }

    public function testMysqlCannotPromiseTransactionalDdlEvenWithLockTimeoutDisabled(): void
    {
        $client = $this->client('mysql');
        $name = 'archetype_tx_all_' . bin2hex(random_bytes(6));
        $from = $this->writeSnapshot(['driver' => 'mysql', 'tables' => []]);
        $to = $this->writeSnapshot(['tables' => [$name => ['columns' => ['id' => ['type' => 'int', 'nullable' => false]]]]]);
        $tool = new SchemaTool();
        $id = $tool->execute(new SchemaOptions('apply', from: $from, to: $to, dryRun: true))->applyInfo['migrationId'];
        try {
            $before = $tool->execute(new SchemaOptions('status', db: 'mysql'))->status;
            $empty = $tool->execute(new SchemaOptions('apply', from: $from, to: $from, txScope: 'all'));
            self::assertTrue($empty->skipped);
            self::assertFalse($empty->applyInfo['policy']['txEffective']);
            foreach ([0, 30] as $timeout) {
                $command = new CommandTester(new SchemaCommand());
                $args = [
                    'action' => 'apply', '--from' => $from, '--to' => $to, '--tx-scope' => 'all',
                    '--lock-timeout' => $timeout, '--retry' => 1, '--json' => true,
                ];
                self::assertSame(2, $command->execute($args), $command->getDisplay());
                $error = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['error'];
                self::assertStringContainsString('--tx-scope=all', $error['message']);
                self::assertSame(0, $command->execute($args + ['--preflight-only' => true]));
                $preflight = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['apply']['preflight'];
                self::assertSame('block', $preflight['decision']);
                self::assertSame([$error['message']], $preflight['reasons']);
                self::assertSame([], $client->select(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :name',
                    ['name' => $name]
                ));
                self::assertSame($before, $tool->execute(new SchemaOptions('status', db: 'mysql'))->status);
            }
        } finally {
            $client->update("DROP TABLE IF EXISTS {$name}");
            if ($tool->execute(new SchemaOptions('status', db: 'mysql'))->status['tableExists']) {
                $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $id]);
            }
            unlink($from);
            unlink($to);
        }
    }

    /** @dataProvider databaseDrivers */
    public function testContinueOnErrorReportsPartialDdlAndKeepsTheFailedStatement(string $db, string $driver): void
    {
        $client = $this->client($db);
        $name = 'archetype_continue_' . bin2hex(random_bytes(6));
        $column = ['type' => 'int', 'nullable' => true];
        $from = $this->writeSnapshot(['driver' => $driver, 'tables' => [
            $name => ['columns' => ['id' => $column]],
        ]]);
        $to = $this->writeSnapshot(['driver' => $driver, 'tables' => [
            $name => ['columns' => ['id' => $column, 'aa' => $column, 'bb' => $column, 'cc' => $column]],
        ]]);
        $report = $from . '.report';
        $client->update("CREATE TABLE {$name} (id int, bb int)");
        try {
            $command = new CommandTester(new SchemaCommand());
            $args = [
                'action' => 'apply', '--db' => $db, '--from' => $from, '--to' => $to,
                '--tx-scope' => 'none', '--continue-on-error' => true, '--report-out' => $report,
            ];
            $code = $command->execute($args);
            $payload = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
            $apply = $payload['apply'];
            $id = $apply['migrationId'];
            self::assertFalse($apply['applied']);
            self::assertSame(1, $apply['policy']['attempts']);
            self::assertSame(1, $apply['failedStatements']);
            self::assertStringStartsWith('#2 ', $apply['errors'][0]);
            self::assertSame([], $client->select("SELECT aa, bb, cc FROM {$name}"));
            $rows = $client->select('SELECT status, error FROM schema_migrations WHERE migration_id = :id', ['id' => $id]);
            self::assertSame([['status' => 'failed', 'error' => $apply['errors'][0]]], $rows);
            self::assertSame(ToolException::EXIT_DB, $code, $command->getDisplay());
            self::assertStringNotContainsString('Applied 3 statement(s)', $command->getDisplay());
            self::assertStringContainsString('#2 ', $command->getDisplay());
            self::assertStringContainsString($report, $command->getDisplay());

            // A new explicit run finds all three columns already present.
            self::assertSame(ToolException::EXIT_DB, $command->execute($args + ['--json' => true]));
            $json = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($report, $json['reportPath']);
            unset($json['reportPath']);
            self::assertSame($json, json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR));
            self::assertSame(3, $json['apply']['failedStatements']);
            self::assertSame(['#1 ', '#2 ', '#3 '], array_map(static fn(string $error) => substr($error, 0, 3), $json['apply']['errors']));
            self::assertSame(implode("\n", $json['apply']['errors']), $json['apply']['history']['error']);
            self::assertSame('failed', $json['apply']['history']['status']);

            $hook = $this->writeHookScript("#!/bin/sh\nexit 7\n");
            self::assertSame(ToolException::EXIT_HOOK, $command->execute($args + ['--post-hook' => [$hook]]));
            self::assertStringContainsString("Migration {$id} recorded as failed", $command->getDisplay());
            self::assertSame([['status' => 'failed']], $client->select(
                'SELECT status FROM schema_migrations WHERE migration_id = :id', ['id' => $id]
            ));
        } finally {
            $client->update("DROP TABLE IF EXISTS {$name}");
            if (isset($id)) {
                $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $id]);
            }
            unlink($from);
            unlink($to);
            if (is_file($report)) {
                unlink($report);
            }
        }
    }

    /** @dataProvider databaseDrivers */
    public function testStatusAfterForcedReapplicationUsesDateBeforeId(string $db, string $driver): void
    {
        $client = $this->client($db);
        $tool = new SchemaTool();
        $command = new CommandTester(new SchemaCommand());
        $prefix = 'archetype_repeat_' . bin2hex(random_bytes(6));
        $empty = $this->writeSnapshot(['driver' => $driver, 'tables' => []]);
        $files = $ids = [];
        try {
            foreach (['a', 'b'] as $suffix) {
                $files[$suffix] = $this->writeSnapshot(['tables' => [$prefix . $suffix => [
                    'columns' => ['id' => ['type' => 'integer', 'nullable' => false]],
                ]]]);
                $result = $tool->execute(new SchemaOptions('apply', db: $db, from: $empty, to: $files[$suffix]));
                $ids[$suffix] = $result->applyInfo['migrationId'];
                self::assertTrue($result->applied);
            }
            // Age both rows without relying on the clock crossing a second boundary.
            $client->update("UPDATE schema_migrations SET applied_at = '2001-01-01 00:00:00' WHERE migration_id IN (:a, :b)", $ids);
            $lookup = 'SELECT id, applied_at FROM schema_migrations WHERE migration_id = :id';
            $old = $client->select($lookup, ['id' => $ids['a']])[0];
            $apply = ['action' => 'apply', '--db' => $db, '--from' => $empty, '--to' => $files['a'], '--json' => true];
            self::assertSame(0, $command->execute($apply));
            self::assertTrue(json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['apply']['skipped']);
            self::assertSame($old, $client->select($lookup, ['id' => $ids['a']])[0]);
            $scope = $driver === 'pgsql' ? 'all' : 'auto';
            self::assertSame(0, $command->execute($apply + ['--force' => true, '--tx-scope' => $scope]));
            $repeated = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['apply'];
            self::assertTrue($repeated['applied']);
            self::assertSame($scope, $repeated['policy']['txScope']);
            self::assertSame($driver === 'pgsql', $repeated['policy']['txEffective']);
            self::assertSame($ids['a'], $repeated['migrationId']);
            $new = $client->select($lookup, ['id' => $ids['a']])[0];
            self::assertSame($old['id'], $new['id']);
            self::assertNotSame($old['applied_at'], $new['applied_at']);
            $status = $tool->execute(new SchemaOptions('status', db: $db, statusLimit: 1))->status;
            self::assertSame([$ids['a']], array_column($status['rows'], 'migrationId'));
            self::assertSame($new['applied_at'], $status['summary']['lastAppliedAt']);
            self::assertSame(1, $status['summary']['success']);
            self::assertSame(0, $command->execute(['action' => 'status', '--db' => $db, '--limit' => 1, '--json' => true]));
            self::assertSame($status, json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            foreach ($ids as $id) {
                $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id', ['id' => $id]);
            }
            foreach ($files as $suffix => $file) {
                $client->update("DROP TABLE IF EXISTS {$prefix}{$suffix}");
                unlink($file);
            }
            unlink($empty);
        }
    }

    /** @dataProvider databaseDrivers */
    public function testMappingPlanCreatesAndDropsTable(string $db, string $driver): void
    {
        $client = $this->client($db);
        $table = 'archetype_e2e_notes_' . bin2hex(random_bytes(6));
        $quoted = $this->quoteIdent($driver, $table);
        $schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $lookup = "SELECT 1 FROM information_schema.tables WHERE table_schema = {$schema} AND table_name = :name";
        self::assertSame([], $client->select($lookup, ['name' => $table]));

        $dir = sys_get_temp_dir() . '/' . $table;
        mkdir($dir, 0700);
        $snapshot = $this->writeSnapshot(['driver' => $driver, 'tables' => []]);
        $paths = [$dir . '/z-base.xml', $dir . '/a-notes.xml'];
        try {
            $xml = <<<XML
<mapper namespace="App\Notes">
    <resultMap id="NoteMap" type="App\Notes\Note" table="{$table}">
        <id property="id" column="id" dbType="integer"/>
        <result property="stationId" column="station_id" dbType="integer" nullable="false"/>
        <result property="body" column="body" dbType="text" nullable="false"/>
        <index columns="station_id,id"/>
    </resultMap>
</mapper>
XML;
            file_put_contents($paths[0], str_replace('dbType="text"', 'dbType="integer"', $xml));
            file_put_contents($paths[1], $xml);
            $result = (new SchemaTool())->execute(new SchemaOptions(
                action: 'plan', from: $snapshot, toMapping: $paths, json: true,
            ));
            $migration = $result->plan['migration'];
            self::assertSame($driver, $migration['driver']);
            self::assertCount(2, $migration['up']['statements']);
            self::assertCount(1, $migration['down']['statements']);

            foreach ($migration['up']['statements'] as $statement) {
                $client->update($statement);
            }
            self::assertCount(1, $client->select($lookup, ['name' => $table]));
            $client->update("INSERT INTO {$quoted} (id, station_id, body) VALUES (1, 2, 'Sensor moved')");
            self::assertSame([['body' => 'Sensor moved']], $client->select("SELECT body FROM {$quoted} WHERE id = 1"));
            $exported = (new SchemaExporter())->export($client);
            self::assertArrayHasKey($table, $exported['tables']);
            $index = 'idx_' . $table . '_station_id_id';
            self::assertSame(['station_id', 'id'], $exported['tables'][$table]['indexes'][$index]['columns']);
            $exported['tables'] = [$table => $exported['tables'][$table]];
            file_put_contents($snapshot, json_encode($exported, JSON_THROW_ON_ERROR));
            $repeat = (new SchemaTool())->execute(new SchemaOptions(
                action: 'plan', from: $snapshot, toMapping: $paths, json: true,
            ));
            self::assertSame([], $repeat->plan['migration']['up']['statements']);
            self::assertSame([], $repeat->plan['migration']['down']['statements']);
            $restore = (new SchemaSqlGenerator())->generate(
                $exported,
                ['tables' => []],
            );
            self::assertSame($migration['down']['statements'], $restore['up']['statements']);
            $client->update($migration['down']['statements'][0]);
            self::assertSame([], $client->select($lookup, ['name' => $table]));
            foreach ($restore['down']['statements'] as $statement) {
                $client->update($statement);
            }
            $restored = (new SchemaExporter())->export($client);
            self::assertSame($exported['tables'][$table], $restored['tables'][$table]);
            self::assertSame([], $client->select("SELECT id, body FROM {$quoted}"));
        } finally {
            foreach ($paths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($dir);
            unlink($snapshot);
            $client->update("DROP TABLE IF EXISTS {$quoted}");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testRollbackRestoresADroppedPrimaryKey(string $db, string $driver): void
    {
        $client = $this->client($db);
        $table = 'archetype_e2e_pk_' . bin2hex(random_bytes(6));
        $quoted = $this->quoteIdent($driver, $table);
        $schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
        $keys = "SELECT 1 FROM information_schema.table_constraints
                 WHERE table_schema = {$schema} AND table_name = :name AND constraint_type = 'PRIMARY KEY'";
        $columns = ['id' => ['type' => 'integer', 'nullable' => false]];
        $diff = (new SchemaSqlGenerator())->generate(
            ['driver' => $driver, 'tables' => [$table => ['columns' => $columns, 'primaryKey' => ['id']]]],
            ['tables' => [$table => ['columns' => $columns, 'primaryKey' => []]]],
        );

        $client->update("CREATE TABLE {$quoted} (id integer NOT NULL PRIMARY KEY)");
        try {
            $client->update("INSERT INTO {$quoted} (id) VALUES (1)");
            self::assertCount(1, $client->select($keys, ['name' => $table]));
            foreach ($diff['up']['statements'] as $statement) {
                $client->update($statement);
            }
            self::assertSame([], $client->select($keys, ['name' => $table]));
            foreach ($diff['down']['statements'] as $statement) {
                $client->update($statement);
            }
            self::assertCount(1, $client->select($keys, ['name' => $table]));
            self::assertCount(1, $client->select("SELECT id FROM {$quoted} WHERE id = 1"));
        } finally {
            $client->update("DROP TABLE IF EXISTS {$quoted}");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testCompositeForeignKeysKeepColumnPairsForPrimaryAndUniqueIndexes(string $db, string $driver): void
    {
        $client = $this->client($db);
        $table = 'arc_composite_' . bin2hex(random_bytes(6));
        $client->update("CREATE TABLE {$table} (
            tenant_id integer NOT NULL, id integer NOT NULL, code integer NOT NULL,
            parent_id integer NULL, parent_tenant integer NULL, next_code integer NULL,
            label varchar(20) DEFAULT 'NULL',
            PRIMARY KEY (tenant_id, id)
        )");
        try {
            $client->update("CREATE UNIQUE INDEX {$table}_code ON {$table} (code, tenant_id)");
            $client->update("ALTER TABLE {$table} ADD CONSTRAINT {$table}_parent
                FOREIGN KEY (parent_tenant, parent_id) REFERENCES {$table} (tenant_id, id) ON DELETE SET NULL");
            $client->update("ALTER TABLE {$table} ADD CONSTRAINT {$table}_next
                FOREIGN KEY (next_code, tenant_id) REFERENCES {$table} (code, tenant_id) ON UPDATE CASCADE");

            $snapshot = (new SchemaExporter())->export($client);
            $definition = $snapshot['tables'][$table];
            self::assertSame($driver, $snapshot['driver']);
            self::assertNull($definition['columns']['parent_id']['default']);
            if ($driver === 'mysql') {
                self::assertSame(['literal' => 'NULL'], $definition['columns']['label']['default']);
            } else {
                self::assertStringContainsString('NULL', $definition['columns']['label']['default']);
            }
            $parent = $definition['foreignKeys'][$table . '_parent'];
            self::assertSame(['parent_tenant', 'parent_id'], $parent['columns']);
            self::assertSame(['tenant_id', 'id'], $parent['refColumns']);
            self::assertSame('SET NULL', $parent['onDelete']);
            $next = $definition['foreignKeys'][$table . '_next'];
            self::assertSame(['next_code', 'tenant_id'], $next['columns']);
            self::assertSame(['code', 'tenant_id'], $next['refColumns']);
            self::assertSame('CASCADE', $next['onUpdate']);
        } finally {
            $client->update("DROP TABLE IF EXISTS {$table}");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testNewTableEnforcesItsForeignKeyAndRoundTripsThroughThePlan(string $db, string $driver): void
    {
        $client = $this->client($db);
        $suffix = bin2hex(random_bytes(6));
        $stations = "arc_stations_{$suffix}";
        $notes = "arc_notes_{$suffix}";
        $fk = "fk_notes_station_{$suffix}";
        $index = "ix_notes_station_{$suffix}";
        $id = ['type' => 'integer', 'nullable' => false];
        $before = ['driver' => $driver, 'tables' => [
            $stations => ['columns' => ['id' => $id], 'primaryKey' => ['id']],
        ]];
        $after = $before;
        $after['tables'][$notes] = [
            'columns' => ['id' => $id, 'station_id' => $id],
            'primaryKey' => ['id'],
            'indexes' => [$index => ['columns' => ['station_id']]],
            'foreignKeys' => [$fk => ['columns' => ['station_id'], 'refTable' => $stations, 'refColumns' => ['id']]],
        ];
        $from = $this->writeSnapshot($before);
        $to = $this->writeSnapshot($after);
        $tool = new SchemaTool();
        $client->update("CREATE TABLE {$stations} (id integer NOT NULL PRIMARY KEY)");
        try {
            $client->update("INSERT INTO {$stations} (id) VALUES (1)");
            $approval = $this->writeFile();
            $plan = $tool->execute(new SchemaOptions(action: 'plan', db: $db, from: $from, to: $to, out: $approval));
            $migration = $plan->plan['migration'];
            self::assertCount(3, $migration['up']['statements']);
            $apply = $tool->execute(new SchemaOptions(action: 'apply', db: $db, from: $from, to: $to));
            self::assertTrue($apply->applied);
            self::assertSame($migration['up']['statements'], $apply->sqlDiff['up']['statements']);
            self::assertSame(3, $apply->executedStatements);
            $client->update("INSERT INTO {$notes} (id, station_id) VALUES (10, 1)");
            try {
                $client->update("INSERT INTO {$notes} (id, station_id) VALUES (11, 2)");
                self::fail('A row without a parent must be rejected.');
            } catch (\PDOException $error) {
                self::assertSame($driver === 'pgsql' ? '23503' : '23000', $error->getCode());
            }
            $export = (new SchemaExporter())->export($client);
            $export['tables'] = array_intersect_key($export['tables'], $after['tables']);
            self::assertSame(['station_id'], $export['tables'][$notes]['indexes'][$index]['columns']);
            self::assertSame($stations, $export['tables'][$notes]['foreignKeys'][$fk]['refTable']);
            self::assertSame([], (new SchemaDiffer())->diff($export, $after)['changes']);
            $actual = $this->writeSnapshot($export);
            $repeat = $tool->execute(new SchemaOptions(action: 'plan', from: $actual, to: $to, json: true));
            self::assertSame([], $repeat->plan['migration']['up']['statements']);
            self::assertSame([], $repeat->plan['migration']['down']['statements']);

            $options = ['db' => $db, 'from' => $from, 'to' => $to, 'rollback' => true];
            $strict = ['compatStrict' => true, 'manualStrict' => true, 'failOnUnapprovedManual' => true];
            $preview = $tool->execute(new SchemaOptions('apply', ...$options, ...$strict, preflightOnly: true));
            self::assertSame('block', $preview->applyInfo['preflight']['decision']);
            self::assertSame(1, $preview->applyInfo['preflight']['compatibility']['breakingCount']);
            $downKey = ['id' => $preview->applyInfo['migrationId'], 'direction' => 'down'];
            $history = 'SELECT status, statements_count FROM schema_migrations WHERE migration_id = :id AND direction = :direction';
            foreach ([20 => $strict, 23 => [], 24 => ['manualApprovalPlan' => $approval, 'failOnUnapprovedManual' => true]] as $code => $flags) {
                try {
                    $tool->execute(new SchemaOptions('apply', ...$options, ...$flags));
                    self::fail('A blocked rollback reached the database.');
                } catch (ToolException $error) {
                    self::assertSame($code, $error->exitCode());
                }
                self::assertSame([], $client->select($history, $downKey));
                self::assertCount(1, $client->select("SELECT id FROM {$notes} WHERE id = :id", ['id' => 10]));
            }

            $document = $plan->plan;
            $document['migration']['down']['manualSteps'][0]['status'] = 'done';
            file_put_contents($approval, json_encode($document, JSON_THROW_ON_ERROR));
            $approved = new SchemaOptions(
                'apply', ...$options, idempotentStrict: true, failOnUnapprovedManual: true, manualApprovalPlan: $approval,
            );
            $down = $tool->execute($approved);
            self::assertTrue($down->applied);
            self::assertTrue($down->applyInfo['manualApproval']['verified']);
            self::assertSame($downKey['id'], $down->applyInfo['migrationId']);
            self::assertSame(1, $down->executedStatements);
            $row = $client->select($history, $downKey);
            self::assertCount(1, $row);
            self::assertSame('success', $row[0]['status']);
            self::assertSame(1, (int)$row[0]['statements_count']);
            $again = $tool->execute($approved);
            self::assertTrue($again->skipped);
            self::assertFalse($again->applyInfo['historyRecorded']);
            self::assertSame($row, $client->select($history, $downKey));
            self::assertSame($migration['down']['statements'], $down->sqlDiff['down']['statements']);
            self::assertArrayNotHasKey($notes, (new SchemaExporter())->export($client)['tables']);
            self::assertCount(1, $client->select("SELECT id FROM {$stations} WHERE id = 1"));
        } finally {
            unlink($from);
            unlink($to);
            if (isset($actual)) {
                unlink($actual);
            }
            $client->update("DROP TABLE IF EXISTS {$notes}");
            $client->update("DROP TABLE IF EXISTS {$stations}");
            foreach ([$apply ?? null, $down ?? null] as $result) {
                if ($result?->applied) {
                    $client->delete('DELETE FROM schema_migrations WHERE migration_id = :id AND direction = :direction', [
                        'id' => $result->applyInfo['migrationId'],
                        'direction' => $result->direction,
                    ]);
                }
            }
        }
    }

    /** @dataProvider databaseDrivers */
    public function testMutualReferencesSurviveIndexReplacementAndRollback(string $db, string $driver): void
    {
        $client = $this->client($db);
        $suffix = bin2hex(random_bytes(6));
        $group = "arc_groups_{$suffix}";
        $member = "arc_members_{$suffix}";
        $lead = "fk_lead_{$suffix}";
        $owner = "fk_owner_{$suffix}";
        $id = ['type' => 'integer', 'nullable' => false];
        $empty = ['driver' => $driver, 'tables' => []];
        $target = ['tables' => [
            $member => [
                'columns' => ['id' => $id, 'group_code' => $id],
                'primaryKey' => ['id'],
                'indexes' => [$member . '_code' => ['columns' => ['group_code']]],
                'foreignKeys' => [$owner => ['columns' => ['group_code'], 'refTable' => $group, 'refColumns' => ['code']]],
            ],
            $group => [
                'columns' => ['id' => $id, 'code' => $id, 'lead_id' => ['type' => 'integer', 'nullable' => true]],
                'primaryKey' => ['id'],
                'indexes' => [$group . '_code' => ['columns' => ['code'], 'unique' => true]],
                'foreignKeys' => [$lead => [
                    'columns' => ['lead_id'], 'refTable' => $member, 'refColumns' => ['id'], 'onDelete' => 'SET NULL',
                ]],
            ],
        ]];
        $generator = new SchemaSqlGenerator();
        $exporter = new SchemaExporter();
        $create = $generator->generate($empty, $target);
        try {
            foreach ($create['up']['statements'] as $statement) {
                $client->update($statement);
            }
            $actual = $exporter->export($client);
            $actual['tables'] = array_intersect_key($actual['tables'], $target['tables']);
            self::assertSame([], (new SchemaDiffer())->diff($actual, $target)['changes']);
            self::assertSame([], $generator->generate($actual, $target)['up']['statements']);

            $client->update("INSERT INTO {$group} (id, code) VALUES (1, 42)");
            $client->update("INSERT INTO {$member} (id, group_code) VALUES (11, 42)");
            $client->update("UPDATE {$group} SET lead_id = 11 WHERE id = 1");
            $renamed = $target;
            foreach ([$group, $member] as $table) {
                $renamed['tables'][$table]['indexes'] = [
                    $table . '_by_code' => $target['tables'][$table]['indexes'][$table . '_code'],
                ];
            }
            $replace = $generator->generate($actual, $renamed);
            foreach (['up' => $renamed, 'down' => $target] as $direction => $expected) {
                foreach ($replace[$direction]['statements'] as $statement) {
                    $client->update($statement);
                }
                $current = $exporter->export($client);
                $current['tables'] = array_intersect_key($current['tables'], $expected['tables']);
                self::assertSame([], $generator->generate($current, $expected)['up']['statements']);
                self::assertCount(1, $client->select("SELECT id FROM {$group} WHERE lead_id = 11"));
            }

            $client->delete("DELETE FROM {$member} WHERE id = 11");
            self::assertCount(1, $client->select("SELECT id FROM {$group} WHERE lead_id IS NULL"));
            $drop = $generator->generate($target, $empty);
            self::assertSame($create['down']['statements'], $drop['up']['statements']);
            self::assertSame($driver === 'pgsql', $drop['up']['idempotent']);
            $runs = $drop['up']['idempotent'] ? 2 : 1;
            for ($run = 0; $run < $runs; ++$run) {
                foreach ($drop['up']['statements'] as $statement) {
                    $client->update($statement);
                }
                self::assertSame([], array_intersect_key($exporter->export($client)['tables'], $target['tables']));
            }
        } finally {
            $remaining = $exporter->export($client)['tables'];
            if (isset($remaining[$group]['foreignKeys'][$lead])) {
                $drop = $driver === 'pgsql' ? 'DROP CONSTRAINT' : 'DROP FOREIGN KEY';
                $client->update("ALTER TABLE {$group} {$drop} {$lead}");
            }
            $client->update("DROP TABLE IF EXISTS {$member}");
            $client->update("DROP TABLE IF EXISTS {$group}");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testChangingTheReferencedPrimaryKeyBeforeDroppingItsColumn(string $db, string $driver): void
    {
        $client = $this->client($db);
        $suffix = bin2hex(random_bytes(6));
        $parent = 'arc_parent_' . $suffix;
        $child = 'arc_child_' . $suffix;
        $id = ['type' => 'integer', 'nullable' => false];
        $from = ['driver' => $driver, 'tables' => [
            $parent => ['columns' => ['id' => $id], 'primaryKey' => ['id']],
            $child => [
                'columns' => ['id' => $id, 'parent_id' => $id],
                'primaryKey' => ['id'],
                'foreignKeys' => ['fk_parent_' . $suffix => [
                    'columns' => ['parent_id'], 'refTable' => $parent, 'refColumns' => ['id'],
                ]],
            ],
        ]];
        $generator = new SchemaSqlGenerator();
        $initial = $generator->generate(['tables' => []], $from);
        try {
            foreach ($initial['up']['statements'] as $statement) {
                $client->update($statement);
            }
            foreach ([true, false] as $keepOldColumn) {
                $to = $from;
                $to['tables'][$parent] = ['columns' => ['code' => $id], 'primaryKey' => ['code']];
                if ($keepOldColumn) {
                    $to['tables'][$parent]['columns']['id'] = $id;
                    $to['tables'][$parent]['indexes']['ux_id_' . $suffix] = ['columns' => ['id'], 'unique' => true];
                } else {
                    $to['tables'][$child]['foreignKeys']['fk_parent_' . $suffix]['refColumns'] = ['code'];
                }
                $plan = $generator->generate($from, $to);
                foreach (['up' => $to, 'down' => $from] as $direction => $expected) {
                    foreach ($plan[$direction]['statements'] as $statement) {
                        $client->update($statement);
                    }
                    $actual = (new SchemaExporter())->export($client);
                    $actual['tables'] = array_intersect_key($actual['tables'], $from['tables']);
                    self::assertSame([], $generator->generate($actual, $expected)['up']['statements']);
                }
            }
        } finally {
            $client->update("DROP TABLE IF EXISTS {$child}");
            $client->update("DROP TABLE IF EXISTS {$parent}");
        }
    }

    /** @dataProvider databaseDrivers */
    public function testSchemaApply(string $db, string $driver): void
    {
        $client = $this->client($db);
        $suffix = substr(bin2hex((string)random_bytes(6)), 0, 12);
        $table = 'archetype_e2e_schema_apply_' . $suffix;
        $quotedTable = $this->quoteIdent($driver, $table);
        $manualTable = 'archetype_e2e_schema_manual_' . $suffix;
        $quotedManualTable = $this->quoteIdent($driver, $manualTable);

        $fromFile = $this->writeSnapshot([
            'driver' => $driver,
            'tables' => [],
        ]);
        $toFile = $this->writeSnapshot([
            'driver' => $driver,
            'tables' => [
                $table => [
                    'columns' => [
                        'id' => ['type' => 'INT', 'nullable' => false, 'default' => null],
                        'email' => ['type' => 'VARCHAR(255)', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);
        $manualFromFile = $this->writeSnapshot([
            'driver' => $driver,
            'tables' => [
                $manualTable => [
                    'columns' => [
                        'id' => ['type' => 'INT', 'nullable' => false, 'default' => null],
                        'name' => ['type' => 'VARCHAR(255)', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);
        $manualToFile = $this->writeSnapshot([
            'driver' => $driver,
            'tables' => [
                $manualTable => [
                    'columns' => [
                        'id' => ['type' => 'INT', 'nullable' => false, 'default' => null],
                        'full_name' => ['type' => 'VARCHAR(255)', 'nullable' => true, 'default' => null],
                    ],
                    'primaryKey' => ['id'],
                    'foreignKeys' => [],
                    'indexes' => [],
                ],
            ],
        ]);

        $tool = new SchemaTool(ProjectRoot::path());
        $actor = 'schema-e2e';

        try {
            $client->update('DROP TABLE IF EXISTS ' . $quotedTable);

            $first = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                db: $db,
                lockTimeoutSeconds: 5,
                actor: $actor
            ));

            self::assertSame('apply', $first->action);
            self::assertTrue($first->applied);
            self::assertFalse($first->skipped);
            self::assertSame('up', $first->direction);
            self::assertGreaterThan(0, $first->executedStatements);
            self::assertIsArray($first->applyInfo);
            self::assertTrue((bool)($first->applyInfo['historyRecorded'] ?? false));
            self::assertSame('success', $first->applyInfo['history']['status'] ?? null);
            self::assertSame($actor, $first->applyInfo['history']['actor'] ?? null);
            $migrationId = (string)($first->applyInfo['migrationId'] ?? '');
            self::assertSame(40, strlen($migrationId));

            $historyRows = $client->select(
                'SELECT status, checksum, actor, started_at, finished_at, error
FROM schema_migrations
WHERE migration_id = :id AND direction = :direction',
                [
                    'id' => $migrationId,
                    'direction' => 'up',
                ]
            );
            self::assertCount(1, $historyRows);
            $history = $historyRows[0];
            self::assertSame('success', strtolower((string)($history['status'] ?? '')));
            self::assertSame($migrationId, (string)($history['checksum'] ?? ''));
            self::assertSame($actor, (string)($history['actor'] ?? ''));
            self::assertNotNull($history['started_at'] ?? null);
            self::assertNotNull($history['finished_at'] ?? null);
            self::assertTrue(($history['error'] ?? null) === null || (string)$history['error'] === '');

            $client->select('SELECT 1 FROM ' . $quotedTable . ' LIMIT 1');

            $second = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                db: $db,
                lockTimeoutSeconds: 5
            ));

            self::assertFalse($second->applied);
            self::assertTrue($second->skipped);
            self::assertIsArray($second->applyInfo);
            self::assertFalse((bool)($second->applyInfo['historyRecorded'] ?? true));

            $third = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                db: $db,
                force: true,
                lockTimeoutSeconds: 5,
                actor: $actor
            ));

            self::assertTrue($third->applied);
            self::assertFalse($third->skipped);
            self::assertIsArray($third->applyInfo);
            self::assertTrue((bool)($third->applyInfo['forced'] ?? false));
            self::assertTrue((bool)($third->applyInfo['historyRecorded'] ?? false));

            $fourth = $tool->execute(new SchemaOptions(
                action: 'apply',
                from: $fromFile,
                to: $toFile,
                db: $db,
                rollback: true,
                allowManual: true,
                lockTimeoutSeconds: 5,
                actor: $actor
            ));

            self::assertTrue($fourth->applied);
            self::assertFalse($fourth->skipped);
            self::assertSame('down', $fourth->direction);
            self::assertIsArray($fourth->applyInfo);
            self::assertTrue((bool)($fourth->applyInfo['historyRecorded'] ?? false));
            $downMigrationId = (string)($fourth->applyInfo['migrationId'] ?? '');
            self::assertSame(40, strlen($downMigrationId));

            $downHistoryRows = $client->select(
                'SELECT status, checksum, actor, started_at, finished_at, error
FROM schema_migrations
WHERE migration_id = :id AND direction = :direction',
                [
                    'id' => $downMigrationId,
                    'direction' => 'down',
                ]
            );
            self::assertCount(1, $downHistoryRows);
            $downHistory = $downHistoryRows[0];
            self::assertSame('success', strtolower((string)($downHistory['status'] ?? '')));
            self::assertSame($downMigrationId, (string)($downHistory['checksum'] ?? ''));
            self::assertSame($actor, (string)($downHistory['actor'] ?? ''));
            self::assertNotNull($downHistory['started_at'] ?? null);
            self::assertNotNull($downHistory['finished_at'] ?? null);
            self::assertTrue(($downHistory['error'] ?? null) === null || (string)$downHistory['error'] === '');

            $tableExistsAfterRollback = true;
            try {
                $client->select('SELECT 1 FROM ' . $quotedTable . ' LIMIT 1');
            } catch (\Throwable) {
                $tableExistsAfterRollback = false;
            }
            self::assertFalse($tableExistsAfterRollback);

            // Both attempts may have the same timestamp. Reusing a row also preserves its original id.
            $up = new SchemaOptions('apply', db: $db, from: $fromFile, to: $toFile);
            $down = new SchemaOptions('apply', db: $db, from: $fromFile, to: $toFile, rollback: true, allowManual: true);
            foreach ([$up, $down, $up] as $change) {
                $result = $tool->execute($change);
                self::assertTrue($result->applied, $change->direction);
                self::assertFalse($result->skipped);
                self::assertTrue($result->applyInfo['historyRecorded']);
                self::assertFalse($result->applyInfo['forced']);
                self::assertSame($change->rollback ? $downMigrationId : $migrationId, $result->applyInfo['migrationId']);
                $repeat = $tool->execute($change);
                self::assertTrue($repeat->skipped);
                self::assertFalse($repeat->applyInfo['historyRecorded']);
                $tables = (new SchemaExporter())->export($client)['tables'];
                self::assertSame(!$change->rollback, isset($tables[$table]));
            }
            self::assertSame([], $client->select('SELECT id FROM ' . $quotedTable));

            $client->update('DROP TABLE IF EXISTS ' . $quotedManualTable);
            $client->update(sprintf(
                'CREATE TABLE %s (id INT NOT NULL, name VARCHAR(255) NULL, PRIMARY KEY (id))',
                $quotedManualTable
            ));

            try {
                $tool->execute(new SchemaOptions(
                    action: 'apply',
                    from: $manualFromFile,
                    to: $manualToFile,
                    db: $db,
                    lockTimeoutSeconds: 5
                ));
                self::fail('Expected manual-block ToolException');
            } catch (ToolException $e) {
                self::assertStringContainsString('Manual migration zones require explicit --allow-manual', $e->getMessage());
                self::assertSame(ToolException::EXIT_MANUAL_BLOCK, $e->exitCode());
            }

            $client->select('SELECT name FROM ' . $quotedManualTable . ' LIMIT 1');
            $fullNameColumnExists = true;
            try {
                $client->select('SELECT full_name FROM ' . $quotedManualTable . ' LIMIT 1');
            } catch (\Throwable) {
                $fullNameColumnExists = false;
            }
            self::assertFalse($fullNameColumnExists);
        } finally {
            foreach ([$fromFile, $toFile, $manualFromFile, $manualToFile] as $snapshot) {
                unlink($snapshot);
            }
            try {
                $client->update('DROP TABLE IF EXISTS ' . $quotedTable);
            } catch (\Throwable) {
            }
            try {
                $client->update('DROP TABLE IF EXISTS ' . $quotedManualTable);
            } catch (\Throwable) {
            }
            try {
                foreach ([$migrationId ?? '', $downMigrationId ?? ''] as $historyMigrationId) {
                    if ($historyMigrationId === '') {
                        continue;
                    }
                    foreach (['up', 'down'] as $direction) {
                        $client->delete(
                            'DELETE FROM schema_migrations WHERE migration_id = :id AND direction = :direction',
                            [
                                'id' => $historyMigrationId,
                                'direction' => $direction,
                            ]
                        );
                    }
                }
            } catch (\Throwable) {
            }
        }
    }

    private function quoteIdent(string $driver, string $name): string
    {
        if ($driver === 'mysql') {
            return '`' . str_replace('`', '``', $name) . '`';
        }
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
