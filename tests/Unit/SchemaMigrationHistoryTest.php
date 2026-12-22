<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\Client;
use Archetype\Database\PdoClient;
use Archetype\Tool\SchemaMigrationHistory;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class SchemaMigrationHistoryTest extends TestCase
{
    public static function drivers(): iterable
    {
        yield 'PostgreSQL' => ['pgsql', 'current_schema()', 'Tenant."A', '"Tenant.""A"'];
        yield 'MySQL / MariaDB' => ['mysql', 'DATABASE()', 'Tenant.`A', '`Tenant.``A`'];
    }

    /** @dataProvider drivers */
    public function testOnlyTheSelectedTableSuppliesRowsAndDates(string $driver, string $current, string $schema, string $quoted): void
    {
        $db = new PdoClient(new SqliteAccess([]));
        $db->update("ATTACH ':memory:' AS {$quoted}");
        $db->update('CREATE TABLE schema_migrations (id int, migration_id text, status text, applied_at text)');
        $db->update("INSERT INTO schema_migrations VALUES (9, 'wrong', 'success', '2030-01-01')");
        $db->update("CREATE TABLE {$quoted}.schema_migrations (id int, migration_id text, status text, applied_at text)");
        $db->update("INSERT INTO {$quoted}.schema_migrations VALUES
            (1, 'again', ' FAILED ', '2026-08-03'),
            (2, 'first', 'running', '2026-08-02'),
            (3, 'second', 'success', '2026-08-02'),
            (4, 'undated', 'custom', NULL)");

        // Simulate only information_schema. Run the actual projection, ordering and limit.
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(3))->method('select')->willReturnCallback(
            static function (string $query, ?array $params = null) use ($db, $current, $schema): array {
                if (str_contains($query, 'information_schema.columns')) {
                    self::assertStringContainsString($current, $query);
                    self::assertStringContainsString('table_schema AS table_schema', $query);
                    self::assertStringContainsString('column_name AS column_name', $query);
                    self::assertStringNotContainsString('JOIN', $query);
                    self::assertStringNotContainsString('column_type', $query);
                    self::assertSame(['schema_name' => $schema, 'table_name' => 'schema_migrations'], $params);
                    return array_map(static fn(string $field) => ['table_schema' => $schema, 'column_name' => $field],
                        ['id', 'migration_id', 'status', 'applied_at']);
                }
                // SQLite sorts NULLs last for DESC even without the PostgreSQL clause.
                $order = $current === 'current_schema()' ? 'applied_at DESC NULLS LAST' : 'applied_at DESC';
                self::assertStringContainsString("ORDER BY {$order}, id DESC", $query);
                return $db->select($query);
            }
        );
        $history = SchemaMigrationHistory::inspect($client, $driver, $schema);
        $one = $history->status(0);
        self::assertSame($driver, $one['driver']);
        self::assertSame($schema, $one['schema']);
        self::assertSame(1, $one['limit']);
        self::assertSame(['again'], array_column($one['rows'], 'migrationId'));
        self::assertSame(['total' => 1, 'success' => 0, 'failed' => 1, 'running' => 0, 'other' => 0,
            'lastAppliedAt' => '2026-08-03'], $one['summary']);
        $all = $history->status(5001);
        self::assertSame(5000, $all['limit']);
        self::assertSame(['again', 'second', 'first', 'undated'], array_column($all['rows'], 'migrationId'));
        self::assertSame(['total' => 4, 'success' => 1, 'failed' => 1, 'running' => 1, 'other' => 1,
            'lastAppliedAt' => '2026-08-03'], $all['summary']);
    }

    public function testMissingTableDoesNotRunASecondQuery(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('select')->willReturn([]);
        $status = SchemaMigrationHistory::inspect($client, 'pgsql')->status(100);
        self::assertFalse($status['tableExists']);
        self::assertNull($status['schema']);
        self::assertSame([], $status['rows']);
        self::assertNull($status['summary']['lastAppliedAt']);
    }

    public function testMalformedMetadataDoesNotMeanAnEmptyOrMissingHistory(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('select')->willReturn([['TABLE_SCHEMA' => 'db', 'COLUMN_NAME' => 'status']]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid column metadata');
        SchemaMigrationHistory::inspect($client, 'mysql');
    }

    public function testLegacyTableWithoutDateOrStatusUsesTheNaturalKeyAndDefaults(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))->method('select')->willReturnCallback(
            static function (string $sql, ?array $params = null): array {
                if ($params !== null) {
                    self::assertNull($params['schema_name']);
                    return [
                        ['table_schema' => 'chosen', 'column_name' => 'MIGRATION_ID'],
                        ['table_schema' => 'chosen', 'column_name' => 'direction'],
                    ];
                }
                self::assertStringContainsString('FROM `chosen`.schema_migrations ORDER BY migration_id DESC, direction DESC LIMIT 1', $sql);
                return [['migration_id' => 'old', 'direction' => 'up']];
            }
        );
        $status = SchemaMigrationHistory::inspect($client, 'mysql', '')->status(1);
        self::assertTrue($status['tableExists']);
        self::assertSame(1, $status['summary']['success']);
        self::assertNull($status['summary']['lastAppliedAt']);
        self::assertSame([[
            'migrationId' => 'old', 'direction' => 'up', 'status' => 'success', 'statementsCount' => 0,
            'startedAt' => null, 'finishedAt' => null, 'appliedAt' => null, 'checksum' => null, 'actor' => null, 'error' => null,
        ]], $status['rows']);
    }

    public function testPartialHistoryDoesNotRequireAnyMissingKeysForSorting(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))->method('select')->willReturnCallback(
            static function (string $sql, ?array $params = null): array {
                if ($params !== null) {
                    return [['table_schema' => 'tenant', 'column_name' => 'status']];
                }
                self::assertSame('SELECT status AS status FROM "tenant".schema_migrations LIMIT 1', $sql);
                return [['status' => 'FAILED']];
            }
        );
        $history = SchemaMigrationHistory::inspect($client, 'pgsql', 'tenant');
        self::assertSame(['status' => true], $history->columns);
        $status = $history->status(1);
        self::assertSame(1, $status['summary']['failed']);
        self::assertSame('', $status['rows'][0]['migrationId']);
        self::assertSame('', $status['rows'][0]['direction']);
    }
}
