<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\Tool\SchemaOptions;
use Archetype\Tool\SchemaTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;

final class DbE2eSchemaApplyTest extends TestCase
{
    public function testSchemaApplyWithPostgres(): void
    {
        $params = $this->pgParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
        }

        $registry = new ClientRegistry();
        $registry->registerPdoPg('default', $params);
        $this->runScenario($registry, 'pg', 'pgsql');
    }

    public function testSchemaApplyWithMySql(): void
    {
        $params = $this->mysqlParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
        }

        $registry = new ClientRegistry();
        $registry->registerPdoMy('default', $params);
        $this->runScenario($registry, 'mysql', 'mysql');
    }

    private function runScenario(ClientRegistry $registry, string $db, string $driver): void
    {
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
        $client = $registry->get('default');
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
