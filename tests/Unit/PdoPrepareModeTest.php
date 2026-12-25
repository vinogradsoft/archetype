<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Database\MySqlPdoAccess;
use Archetype\Database\PdoClient;
use Archetype\Database\PgSqlPdoAccess;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class PdoPrepareModeTest extends TestCase
{
    public function testNamedOptionOverridesDriverOptionAndNativeIsDefault(): void
    {
        $key = PDO::ATTR_EMULATE_PREPARES;
        foreach ([MySqlPdoAccess::class, PgSqlPdoAccess::class] as $type) {
            self::assertFalse((new $type([]))->getOptions()[$key]);
            $params = ['db_options' => [$key => true, PDO::ATTR_TIMEOUT => 5]];
            self::assertTrue((new $type($params))->getOptions()[$key]);
            $options = (new $type($params + ['emulate_prepares' => 'false']))->getOptions();
            self::assertFalse($options[$key]);
            self::assertSame(5, $options[PDO::ATTR_TIMEOUT]);
        }
    }

    public function testFactoryConnectionUsesRequestedMode(): void
    {
        $attributes = [];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('setAttribute')->willReturnCallback(
            static function (int $name, mixed $value) use (&$attributes): bool {
                $attributes[$name] = $value;
                return true;
            }
        );
        new PdoClient(new PgSqlPdoAccess(['emulate_prepares' => 'on']), pdoFactory: static fn() => $pdo);
        self::assertTrue($attributes[PDO::ATTR_EMULATE_PREPARES]);
    }

    public static function directQueryDrivers(): iterable
    {
        yield 'PostgreSQL' => ['pgsql'];
        yield 'MySQL' => ['mysql'];
        yield 'SQLite' => ['sqlite'];
        yield 'unknown' => [null];
    }

    /** @dataProvider directQueryDrivers */
    public function testOnlyPostgresAdaptsDirectQueryTextWithoutPreparingIt(?string $driver): void
    {
        $sql = "SELECT E'cost '\n'\\'$10 :rate\\'' /* outer /* inner */ ? */";
        $expected = $driver === 'pgsql' ? "SELECT E'cost '\n'''$10 :rate''' /* outer    inner    ? */" : $sql;
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchAll')->willReturn([]);
        $statement->expects(self::exactly(2))->method('closeCursor')->willReturn(true);
        $pdo = $this->createMock(PDO::class);
        $pdo->method('setAttribute')->willReturn(true);
        $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn($driver);
        $pdo->expects(self::never())->method('prepare');
        $pdo->expects(self::exactly(2))->method('query')->with($expected)->willReturn($statement);
        $db = new PdoClient(new PgSqlPdoAccess([]), pdoFactory: static fn() => $pdo);
        $before = $db->statementCacheStats();
        self::assertSame([], $db->select($sql));
        self::assertSame([], $db->select($sql, []));
        self::assertSame($before, $db->statementCacheStats());
    }

    public static function incompatibleModes(): iterable
    {
        foreach (['db_attributes', 'db_options'] as $source) {
            yield $source . ' string key' => [[$source => ['timeout' => 5]], $source];
            yield $source . ' non-canonical number' => [[$source => ['01' => true]], $source];
            yield $source . ' non-array' => [[$source => false], $source];
            yield $source . ' silent errors' => [[$source => [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]], 'ERRMODE_EXCEPTION'];
            yield $source . ' warnings' => [[$source => [PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]], 'ERRMODE_EXCEPTION'];
            yield $source . ' numeric keys' => [[$source => [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]], 'FETCH_ASSOC'];
        }
    }

    /** @dataProvider incompatibleModes */
    public function testClientValidatesSettingsBeforeConnecting(array $params, string $requirement): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($requirement);
        new PdoClient(new MySqlPdoAccess($params), pdoFactory: static function (): never {
            self::fail('Invalid database configuration must fail before connecting');
        });
    }

    public function testIntegerAttributeKeysAndValuesPassThroughUnchanged(): void
    {
        $settings = ['0' => false, 10 => 0, 11 => '0', 12 => '', 13 => null];
        $access = new MySqlPdoAccess(['db_attributes' => $settings, 'db_options' => $settings]);
        self::assertSame($settings, $access->getAttributes());
        self::assertSame($settings, array_intersect_key($access->getOptions(), $settings));
    }

    public function testInvalidModeFailsBeforeConnecting(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('emulate_prepares');
        new PdoClient(new MySqlPdoAccess(['emulate_prepares' => 'invalid']), pdoFactory: static function (): never {
            self::fail('Connection must not be attempted');
        });
    }
}
