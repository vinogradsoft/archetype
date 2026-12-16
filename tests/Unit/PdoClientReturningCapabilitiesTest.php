<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\PdoClient;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoClientReturningCapabilitiesTest extends TestCase
{
    public function testConflictUpdateDoesNotPublishAnUnrelatedSqliteRowId(): void
    {
        $client = new PdoClient($this->sqliteAccess());
        $client->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT UNIQUE, hits INTEGER)');
        $client->insert("INSERT INTO tags (name, hits) VALUES ('one', 1), ('two', 2)");
        $sql = "INSERT INTO tags (name, hits) VALUES ('one', 11) ON CONFLICT (name) DO /* update */ UPDATE SET hits=excluded.hits";
        $result = $client->insert($sql);
        self::assertSame(1, $result['rowCount']);
        self::assertSame(1, $client->select('SELECT id FROM tags WHERE hits = 11')[0]['id']);
        self::assertNull($result['lastInsertId']);
        $returning = $client->insert($sql . ' RETURNING id');
        self::assertSame([['id' => 1]], $returning['rows']);
        self::assertNull($returning['lastInsertId']);
        self::assertSame('3', $client->insert("INSERT INTO tags (name) VALUES ('ON CONFLICT DO UPDATE SET')")['lastInsertId']);
    }

    public function testSkippedInsertDoesNotReturnAnIdFromThePreviousStatement(): void
    {
        $client = new PdoClient($this->sqliteAccess());
        $client->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT UNIQUE)');
        self::assertSame('1', $client->insert("INSERT INTO tags (name) VALUES ('one')")['lastInsertId']);
        $skipped = $client->insert("INSERT INTO tags (name) VALUES ('one') ON CONFLICT DO NOTHING");
        self::assertSame(0, $skipped['rowCount']);
        self::assertNull($skipped['lastInsertId']);
    }

    public function testReturningCountsOnlyRowsActuallyWritten(): void
    {
        $client = new PdoClient($this->sqliteAccess());
        $client->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT UNIQUE)');
        $sql = "INSERT INTO tags (name) VALUES ('one'), ('two') ON CONFLICT DO NOTHING RETURNING id";
        $result = $client->insert($sql);
        self::assertSame(2, $result['rowCount']);
        self::assertSame([1, 2], array_column($result['rows'], 'id'));
        self::assertSame(['lastInsertId' => null, 'rowCount' => 0, 'rows' => []], $client->insert($sql));
    }

    public function testReturningInsideValuesParametersAndCommentsIsOrdinaryData(): void
    {
        $client = new PdoClient($this->sqliteAccess(), null, 0, 'off', true);
        $client->update('CREATE TABLE tags (name TEXT)');
        $result = $client->insert(
            "INSERT INTO tags (name) VALUES ('returning'), (:returning) /* RETURNING name */",
            ['returning' => 'bound'],
        );
        self::assertSame(2, $result['rowCount']);
        self::assertSame([], $result['rows']);
        self::assertSame(['returning', 'bound'], array_column($client->select('SELECT name FROM tags ORDER BY rowid'), 'name'));
    }

    public function testReturningModeOffFailsFast(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient($this->sqliteAccess(), null, 0, 'off', true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('returning_mode=off');

        $client->insert('INSERT INTO users (id) VALUES (1) RETURNING id');
    }

    public function testReturningAutoRejectsMysqlWithoutMariaDbReturning(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient($this->sqliteAccess(), null, 0, 'auto', true);
        $this->forceDriverName($client, 'mysql');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RETURNING is not supported');

        $client->insert('INSERT INTO users (id) VALUES (1) RETURNING id');
    }

    public function testMariaDbVersionDetection(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient($this->sqliteAccess(), null, 0, 'auto', true);
        $method = new \ReflectionMethod(PdoClient::class, 'isMariaDbReturningSupported');

        self::assertTrue($method->invoke($client, '10.5.0-MariaDB'));
        self::assertTrue($method->invoke($client, '5.5.5-10.11.7-MariaDB-1:10.11.7+maria~ubu'));
        self::assertFalse($method->invoke($client, '10.4.28-MariaDB'));
        self::assertFalse($method->invoke($client, '8.0.36'));
        self::assertNull($method->invoke($client, null));
    }

    private function forceDriverName(PdoClient $client, string $driverName): void
    {
        $prop = new \ReflectionProperty(PdoClient::class, 'driverName');
        $prop->setValue($client, $driverName);
    }

    private function sqliteAccess(): AbstractPdoDatabaseAccess
    {
        return new class (['connection_name' => 'test']) extends AbstractPdoDatabaseAccess {
            public function getDsn(): string
            {
                return 'sqlite::memory:';
            }
        };
    }
}

