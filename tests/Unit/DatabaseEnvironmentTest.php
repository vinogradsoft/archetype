<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Cli\DiagnosticsCommand;
use Archetype\Database\ClientRegistry;
use Archetype\Database\MySqlPdoAccess;
use Archetype\Database\PgSqlPdoAccess;
use Archetype\Sql\SqlDialect;
use Archetype\Tool\DatabaseConnector;
use Archetype\Tool\DatabaseEnvironment;
use Archetype\Tool\DiagnosticsOptions;
use Archetype\Tool\DiagnosticsTool;
use Archetype\Tool\ToolException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DatabaseEnvironmentTest extends TestCase
{
    private array $original = [];

    protected function setUp(): void
    {
        foreach (['TEST_PG', 'TEST_MYSQL', 'SCHEMA_PG', 'SCHEMA_MYSQL'] as $prefix) {
            foreach (['HOST', 'SOCKET', 'DB', 'USER', 'PASS', 'PORT', 'SSLMODE', 'CHARSET'] as $suffix) {
                $key = "ARCHETYPE_{$prefix}_{$suffix}";
                $this->original[$key] = getenv($key);
                putenv($key);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    private function set(string $prefix, array $values): void
    {
        foreach ($values as $key => $value) {
            putenv("ARCHETYPE_{$prefix}_{$key}={$value}");
        }
    }

    private function diagnostics(?SqlDialect $dialect): ?array
    {
        $registry = new class extends ClientRegistry {
            public ?array $params = null;
            public function registerPdoPg(string $name, array $params): void
            {
                $this->params = $params;
            }
            public function registerPdoMy(string $name, array $params): void
            {
                $this->params = $params;
            }
        };
        $registered = (new \ReflectionMethod(DiagnosticsTool::class, 'registerDiagDb'))
            ->invoke(new DiagnosticsTool(), $registry, $dialect);
        self::assertSame($registry->params !== null, $registered);
        return $registry->params;
    }

    public static function drivers(): iterable
    {
        yield 'postgres' => ['PG', SqlDialect::PgSql];
        yield 'mysql' => ['MYSQL', SqlDialect::MySql];
        yield 'mariadb' => ['MYSQL', SqlDialect::MariaDb];
    }

    /** @dataProvider drivers */
    public function testBothCommandsPreserveZeroBeforeOpeningAConnection(string $kind, SqlDialect $dialect): void
    {
        $this->set("TEST_{$kind}", ['HOST' => 'host', 'DB' => 'db', 'USER' => 'test', 'PASS' => '0', 'PORT' => '1234']);
        $diagnostics = $this->diagnostics($dialect);
        $schema = DatabaseEnvironment::Schema->parameters($kind === 'PG' ? 'pgsql' : 'mysql');
        self::assertTrue($diagnostics['password'] === '0');
        self::assertTrue($schema['password'] === $diagnostics['password']);
        self::assertSame(1234, $diagnostics['port']);
        self::assertSame('default', $diagnostics['connection_name']);
    }

    public function testDiagnosticsOnlyUsesCompleteTestSettingsForTheRequestedDriver(): void
    {
        $this->set('SCHEMA_PG', ['HOST' => 'schema', 'DB' => 'override', 'USER' => 'private']);
        self::assertNull($this->diagnostics(null));
        $this->set('TEST_PG', ['HOST' => '', 'DB' => 'pg', 'USER' => 'user', 'SSLMODE' => 'require']);
        $this->set('TEST_MYSQL', ['DB' => 'my', 'USER' => 'user', 'HOST' => '', 'SOCKET' => '']);
        self::assertNull($this->diagnostics(null));
        $this->set('TEST_MYSQL', ['SOCKET' => '/tmp/test.sock', 'HOST' => 'ignored', 'PORT' => '3210', 'CHARSET' => 'utf8mb4']);
        self::assertNull($this->diagnostics(SqlDialect::PgSql));
        $mysql = $this->diagnostics(null);
        self::assertSame('my', $mysql['dbname']);
        self::assertSame('', $mysql['password']);
        self::assertArrayNotHasKey('host', $mysql);
        self::assertArrayNotHasKey('port', $mysql);
        self::assertSame('mysql:unix_socket=/tmp/test.sock;dbname=my;charset=utf8mb4', (new MySqlPdoAccess($mysql))->getDsn());
        $this->set('TEST_PG', ['HOST' => 'test', 'PASS' => '', 'PORT' => '']);
        $pg = $this->diagnostics(null);
        self::assertSame('', $pg['password']);
        self::assertSame('pgsql:host=test;dbname=pg;sslmode=require', (new PgSqlPdoAccess($pg))->getDsn());
        self::assertSame($mysql, $this->diagnostics(SqlDialect::MariaDb));
        self::assertNull($this->diagnostics(SqlDialect::Sqlite));
    }

    /** @dataProvider drivers */
    public function testSchemaAndSeedFallbackPerSettingWhileDiagnosticsIgnoresOverrides(string $kind, SqlDialect $dialect): void
    {
        $driver = $kind === 'PG' ? 'pgsql' : 'mysql';
        $this->set("TEST_{$kind}", ['HOST' => 'test', 'USER' => 'tester', 'DB' => 'test_db', 'PORT' => '1234', 'PASS' => 'dummy']);
        $this->set("SCHEMA_{$kind}", ['HOST' => '', 'USER' => 'owner', 'DB' => '0', 'PORT' => '', 'PASS' => '0']);
        $schema = DatabaseEnvironment::Schema->parameters($driver);
        self::assertSame('test', $schema['host']);
        self::assertSame(1234, $schema['port']);
        self::assertSame('owner', $schema['username']);
        self::assertSame('0', $schema['dbname']);
        self::assertTrue($schema['password'] === '0');
        $test = $this->diagnostics($dialect);
        self::assertSame('tester', $test['username']);
        self::assertSame('test_db', $test['dbname']);
        self::assertTrue($test['password'] === 'dummy');
        $this->set("SCHEMA_{$kind}", ['PASS' => '']);
        self::assertTrue(DatabaseEnvironment::Schema->parameters($driver)['password'] === $test['password']);
        $this->set("TEST_{$kind}", ['USER' => '']);
        self::assertNull($this->diagnostics($dialect));
        self::assertNotNull(DatabaseEnvironment::Schema->parameters($driver));
    }

    public function testAnExplicitDriverNeverFallsBackToTheOtherConnection(): void
    {
        $this->set('TEST_MYSQL', ['HOST' => 'test', 'USER' => 'tester', 'DB' => 'db']);
        self::assertSame('mysql', DatabaseEnvironment::Schema->register(new ClientRegistry(), null));
        $this->set('SCHEMA_PG', ['HOST' => 'pg', 'USER' => 'owner', 'DB' => 'db']);
        self::assertSame('pgsql', DatabaseEnvironment::Schema->register(new ClientRegistry(), null));
        self::assertSame('mysql', DatabaseEnvironment::Test->register(new ClientRegistry(), null));
        $this->set('TEST_MYSQL', ['HOST' => '']);
        $this->expectException(ToolException::class);
        $this->expectExceptionMessage('Missing MySQL env.');
        (new DatabaseConnector())->connect('mysql');
    }

    public function testDriversKeepTheirOwnOptionsAndExplicitDsn(): void
    {
        $params = [
            'host' => 'local', 'port' => 5555, 'dbname' => 'app', 'charset' => 'utf8mb4', 'sslmode' => 'verify-ca',
            'sslrootcert' => '/cert/ca', 'sslcert' => '/cert/client', 'sslkey' => '/cert/key',
            'sslcrl' => '/cert/revoked', 'application_name' => 'unit;test',
        ];
        self::assertSame(
            'pgsql:host=local;port=5555;dbname=app;sslmode=verify-ca;sslrootcert=/cert/ca;sslcert=/cert/client'
                . ';sslkey=/cert/key;sslcrl=/cert/revoked;application_name=unit\;test',
            (new PgSqlPdoAccess($params))->getDsn(),
        );
        self::assertSame('mysql:host=local;port=5555;dbname=app;charset=utf8mb4', (new MySqlPdoAccess($params))->getDsn());
        self::assertSame('mysql:dbname=explicit', (new MySqlPdoAccess($params, 'mysql:dbname=explicit'))->getDsn());
        self::assertSame('pgsql:dbname=explicit', (new PgSqlPdoAccess($params, 'pgsql:dbname=explicit'))->getDsn());
    }

    public function testDiagnosticsReportsUnavailableDatabaseOnceThroughTheToolContract(): void
    {
        $this->set('TEST_PG', [
            'HOST' => sys_get_temp_dir() . '/absent-' . bin2hex(random_bytes(6)),
            'DB' => 'missing', 'USER' => 'test', 'PASS' => 'local-fixture-value',
        ]);
        $path = __DIR__ . '/../fixtures/xml/merge/weather';
        try {
            (new DiagnosticsTool())->execute(new DiagnosticsOptions([$path], schema: true, strict: true));
            self::fail('Expected an unavailable connection.');
        } catch (ToolException $error) {
            self::assertSame(ToolException::EXIT_DB, $error->exitCode());
            self::assertInstanceOf(\RuntimeException::class, $error->getPrevious());
        }
        $command = new CommandTester(new DiagnosticsCommand());
        self::assertSame(40, $command->execute([
            '--in' => [$path], '--dialect' => 'pg', '--schema' => true, '--no-sql' => true, '--strict' => true,
        ]));
        self::assertSame(1, substr_count($command->getDisplay(), 'PDO connection failed'));
        self::assertStringNotContainsString('local-fixture-value', $command->getDisplay());
    }

    /** @dataProvider drivers */
    public function testNonEmptyIsIndependentOfBooleanConversion(string $kind, SqlDialect $dialect): void
    {
        $this->set("TEST_{$kind}", ['HOST' => '0', 'USER' => '0', 'DB' => '0', 'PORT' => '0', 'CHARSET' => '0', 'SSLMODE' => '0']);
        $params = $this->diagnostics($dialect);
        self::assertNotNull($params);
        self::assertSame('0', $params['username']);
        self::assertSame(0, $params['port']);
        if ($kind === 'PG') {
            self::assertSame('pgsql:host=0;port=0;dbname=0;sslmode=0', (new PgSqlPdoAccess($params))->getDsn());
        } else {
            self::assertSame('mysql:host=0;port=0;dbname=0;charset=0', (new MySqlPdoAccess($params))->getDsn());
            $this->set('TEST_MYSQL', ['SOCKET' => '0']);
            self::assertSame('mysql:unix_socket=0;dbname=0;charset=0', (new MySqlPdoAccess($this->diagnostics($dialect)))->getDsn());
        }
    }
}
