<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\PdoClient;
use PHPUnit\Framework\TestCase;
use Test\Support\ServerDatabase;
use Test\Support\SqliteAccess;

final class ServerDatabaseTest extends TestCase
{
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['ARCHETYPE_TEST_SQL_LOG', 'ARCHETYPE_TEST_SQL_FORMAT'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    public function testLoggingIsOptIn(): void
    {
        putenv('ARCHETYPE_TEST_SQL_FORMAT=json');
        self::assertNull(ServerDatabase::sqlLogger());
        putenv('ARCHETYPE_TEST_SQL_LOG=');
        self::assertNull(ServerDatabase::sqlLogger());
        putenv('ARCHETYPE_TEST_SQL_LOG=0');
        self::assertNull(ServerDatabase::sqlLogger());
    }

    public function testPlainLogPreservesMillisecondsAndMissingDurations(): void
    {
        putenv('ARCHETYPE_TEST_SQL_LOG=1');
        $output = fopen('php://memory', 'w+');
        $logger = ServerDatabase::sqlLogger($output);
        $logger('update', 'UPDATE t SET v = :v', ['v' => 7], 'sample', 1.25);
        $logger('select', 'SELECT 1', null, 'sample', null);
        rewind($output);
        self::assertSame('[sample] update 1.250ms UPDATE t SET v = :v {"v":7}' . PHP_EOL
            . '[sample] select n/a SELECT 1 null' . PHP_EOL, stream_get_contents($output));
        fclose($output);
    }

    public function testPdoActuallyEmitsTheJsonRecord(): void
    {
        putenv('ARCHETYPE_TEST_SQL_LOG=1');
        putenv('ARCHETYPE_TEST_SQL_FORMAT=json');
        $output = fopen('php://memory', 'w+');
        $db = new PdoClient(new SqliteAccess(['connection_name' => 'test']), ServerDatabase::sqlLogger($output));
        self::assertSame([['v' => 7]], $db->select('SELECT :v AS v', ['v' => 7]));
        rewind($output);
        $record = json_decode(stream_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
        fclose($output);
        self::assertIsNumeric($record['duration_ms']);
        self::assertGreaterThanOrEqual(0, $record['duration_ms']);
        unset($record['duration_ms']);
        self::assertSame([
            'type' => 'select', 'connection' => 'test', 'query' => 'SELECT :v AS v', 'values' => ['v' => 7],
        ], $record);
    }
}
