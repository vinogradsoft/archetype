<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\AbstractPdoDatabaseAccess;
use Archetype\Database\PdoClient;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoClientStatementCacheStatsTest extends TestCase
{
    public function testTracksHitsMissesAndRatio(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient($this->sqliteAccess(), null, 8);
        $before = $client->statementCacheStats();

        $client->select('SELECT :v AS value', ['v' => 1]);
        $client->select('SELECT :v AS value', ['v' => 2]);

        $after = $client->statementCacheStats();

        self::assertSame($before['misses'] + 1, $after['misses']);
        self::assertSame($before['hits'] + 1, $after['hits']);
        self::assertGreaterThan(0.0, $after['hitRatio']);
        self::assertSame(8, $after['capacity']);
    }

    public function testTracksEvictionsWhenCacheIsSmall(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite driver is not available');
        }

        $client = new PdoClient($this->sqliteAccess(), null, 1);
        $before = $client->statementCacheStats();

        $client->select('SELECT :a AS value', ['a' => 1]);
        $client->select('SELECT :b AS value', ['b' => 1]);
        $client->select('SELECT :a AS value', ['a' => 2]);

        $after = $client->statementCacheStats();

        self::assertSame($before['misses'] + 3, $after['misses']);
        self::assertGreaterThanOrEqual($before['evictions'] + 1, $after['evictions']);
        self::assertSame(1, $after['capacity']);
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

