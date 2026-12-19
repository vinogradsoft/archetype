<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Schema\SchemaExporter;
use Archetype\Schema\SchemaSqlGenerator;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class DbE2eSchemaApplyTest extends TestCase
{
    public static function databaseDrivers(): iterable
    {
        yield 'PostgreSQL' => ['pg', 'pgsql'];
        yield 'MySQL' => ['mysql', 'mysql'];
    }

    private function client(string $db): PdoClient
    {
        $registry = new ClientRegistry();
        if ($db === 'pg') {
            $params = $this->pgParams();
            if ($params === null) {
                $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
            }
            $registry->registerPdoPg('default', $params);
        } else {
            $params = $this->mysqlParams();
            if ($params === null) {
                $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
            }
            $registry->registerPdoMy('default', $params);
        }
        $client = $registry->get('default');
        self::assertInstanceOf(PdoClient::class, $client);
        return $client;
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
        $path = tempnam(sys_get_temp_dir(), 'schema_export_');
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

            $result = $tool->execute(new SchemaOptions(action: 'plan', db: $db, from: 'db', to: $path, json: true));
            $migration = $result->plan['migration'];
            self::assertSame($driver, $migration['driver']);
            self::assertSame($schema, $migration['schema']);
            self::assertSame(['up' => [], 'down' => []], $migration['statements']);
        } finally {
            unlink($path);
            $client->update("DROP TABLE IF EXISTS {$quoted}");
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
        <result property="body" column="body" dbType="text" nullable="false"/>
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
            self::assertCount(1, $migration['statements']['up']);
            self::assertCount(1, $migration['statements']['down']);

            $client->update($migration['statements']['up'][0]);
            self::assertCount(1, $client->select($lookup, ['name' => $table]));
            $client->update("INSERT INTO {$quoted} (id, body) VALUES (1, 'Sensor moved')");
            self::assertSame([['body' => 'Sensor moved']], $client->select("SELECT body FROM {$quoted} WHERE id = 1"));
            $exported = (new SchemaExporter())->export($client);
            self::assertArrayHasKey($table, $exported['tables']);
            $exported['tables'] = [$table => $exported['tables'][$table]];
            file_put_contents($snapshot, json_encode($exported, JSON_THROW_ON_ERROR));
            $repeat = (new SchemaTool())->execute(new SchemaOptions(
                action: 'plan', from: $snapshot, toMapping: $paths, json: true,
            ));
            self::assertSame(['up' => [], 'down' => []], $repeat->plan['migration']['statements']);
            $restore = (new SchemaSqlGenerator())->generate(
                $exported,
                ['tables' => []],
            );
            self::assertSame($migration['statements']['down'], $restore['statements']);
            $client->update($migration['statements']['down'][0]);
            self::assertSame([], $client->select($lookup, ['name' => $table]));
            $client->update($restore['rollback'][0]);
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
            foreach ($diff['statements'] as $statement) {
                $client->update($statement);
            }
            self::assertSame([], $client->select($keys, ['name' => $table]));
            foreach ($diff['rollback'] as $statement) {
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
            self::assertStringContainsString('NULL', $definition['columns']['label']['default']);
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

        $tool = new SchemaTool($this->rootPath(''));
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

    /**
     * @param array<string,mixed> $snapshot
     */
    private function writeSnapshot(array $snapshot): string
    {
        $file = tempnam(sys_get_temp_dir(), 'schema_');
        if ($file === false) {
            $this->fail('Failed to create temp file');
        }
        if (file_put_contents($file, (string)json_encode($snapshot)) === false) {
            $this->fail('Failed to write snapshot file');
        }
        return $file;
    }

    private function pgParams(): ?array
    {
        $host = getenv('ARCHETYPE_TEST_PG_HOST');
        $db = getenv('ARCHETYPE_TEST_PG_DB');
        $user = getenv('ARCHETYPE_TEST_PG_USER');
        if ($host === false || $db === false || $user === false) {
            return null;
        }

        $params = [
            'host' => $host,
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_PG_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        $port = getenv('ARCHETYPE_TEST_PG_PORT');
        if ($port !== false && $port !== '') {
            $params['port'] = (int)$port;
        }

        $sslmode = getenv('ARCHETYPE_TEST_PG_SSLMODE');
        if ($sslmode !== false && $sslmode !== '') {
            $params['sslmode'] = $sslmode;
        }

        return $params;
    }

    private function mysqlParams(): ?array
    {
        $db = getenv('ARCHETYPE_TEST_MYSQL_DB');
        $user = getenv('ARCHETYPE_TEST_MYSQL_USER');
        $host = getenv('ARCHETYPE_TEST_MYSQL_HOST');
        $socket = getenv('ARCHETYPE_TEST_MYSQL_SOCKET');
        if ($db === false || $user === false || ($host === false && $socket === false)) {
            return null;
        }

        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_MYSQL_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        if ($socket !== false && $socket !== '') {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = getenv('ARCHETYPE_TEST_MYSQL_PORT');
            if ($port !== false && $port !== '') {
                $params['port'] = (int)$port;
            }
        }

        $charset = getenv('ARCHETYPE_TEST_MYSQL_CHARSET');
        if ($charset !== false && $charset !== '') {
            $params['charset'] = $charset;
        }

        return $params;
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        if ($relative === '') {
            return $root;
        }
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
