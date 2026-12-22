<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Database\ClientRegistry;
use Archetype\Tool\DatabaseEnvironment;
use PHPUnit\Framework\Assert;

/** Server tests must never fall back to a schema or seed connection. */
final class ServerDatabase
{
    private const array PREFIX = ['pgsql' => 'PG', 'mysql' => 'MYSQL'];

    /** Each call owns a fresh connection. Scenarios can supply a query counter instead of the optional trace. */
    public static function registry(string $driver, ?callable $logger = null): ClientRegistry
    {
        $params = self::parameters($driver);
        $logger ??= self::sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry = new ClientRegistry();
        match ($driver) {
            'pgsql' => $registry->registerPdoPg('default', $params),
            'mysql' => $registry->registerPdoMy('default', $params),
        };
        return $registry;
    }

    /** @param resource $output */
    public static function sqlLogger($output = STDERR): ?\Closure
    {
        $flag = getenv('ARCHETYPE_TEST_SQL_LOG');
        if ($flag === false || $flag === '' || $flag === '0') {
            return null;
        }
        $json = getenv('ARCHETYPE_TEST_SQL_FORMAT') === 'json';
        return static function (
            string $kind,
            string $sql,
            ?array $bind,
            string $connection,
            ?float $durationMs,
        ) use ($output, $json): void {
            $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;
            if ($json) {
                $line = json_encode([
                    'type' => $kind,
                    'connection' => $connection,
                    'duration_ms' => $durationMs,
                    'query' => $sql,
                    'values' => $bind,
                ], $flags);
            } else {
                $time = $durationMs === null ? 'n/a' : sprintf('%.3fms', $durationMs);
                $line = "[{$connection}] {$kind} {$time} {$sql} " . json_encode($bind, $flags);
            }
            fwrite($output, $line . PHP_EOL);
        };
    }

    /** @return array<string, string|int> */
    public static function parameters(string $driver): array
    {
        $params = DatabaseEnvironment::Test->parameters($driver);
        if ($params === null) {
            $prefix = self::PREFIX[$driver];
            Assert::markTestSkipped("Set ARCHETYPE_TEST_{$prefix}_* for a disposable {$driver} database.");
        }
        return $params;
    }

    /** Schema and seed tools resolve their own connection, with per-setting overrides. */
    public static function assertNoSchemaOverrides(?string $driver = null): void
    {
        $prefix = $driver === null ? implode('|', self::PREFIX) : self::PREFIX[$driver];
        Assert::assertSame([], preg_grep("/^ARCHETYPE_SCHEMA_({$prefix})_/", array_keys(getenv())),
            'Unset ARCHETYPE_SCHEMA_* connection settings before running schema or seed tests.');
    }
}
