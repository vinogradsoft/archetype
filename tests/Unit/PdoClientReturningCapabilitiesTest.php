<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\PdoClient;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoClientReturningCapabilitiesTest extends TestCase
{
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
        $method->setAccessible(true);

        self::assertTrue($method->invoke($client, '10.5.0-MariaDB'));
        self::assertTrue($method->invoke($client, '5.5.5-10.11.7-MariaDB-1:10.11.7+maria~ubu'));
        self::assertFalse($method->invoke($client, '10.4.28-MariaDB'));
        self::assertFalse($method->invoke($client, '8.0.36'));
        self::assertNull($method->invoke($client, null));
    }

    private function forceDriverName(PdoClient $client, string $driverName): void
    {
        $prop = new \ReflectionProperty(PdoClient::class, 'driverName');
        $prop->setAccessible(true);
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

