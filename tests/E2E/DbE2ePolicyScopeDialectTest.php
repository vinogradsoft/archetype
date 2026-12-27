<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\MySqlPdoAccess;
use Archetype\Database\PdoClient;
use Archetype\Database\PgSqlPdoAccess;
use PHPUnit\Framework\TestCase;
use Test\Support\PolicyScopeDialect;
use Test\Support\ServerDatabase;

/** @group security */
final class DbE2ePolicyScopeDialectTest extends TestCase
{
    public static function targets(): iterable
    {
        foreach (['pgsql', 'mysql'] as $driver) {
            foreach (['auto' => false, 'fixed' => true] as $target => $fixed) {
                foreach (['native' => false, 'emulated' => true] as $mode => $emulate) {
                    yield "{$driver} {$target} {$mode}" => [$driver, $fixed, $emulate];
                }
            }
        }
    }

    /** @dataProvider targets */
    public function testScopeKeepsBothBranchesWithinAllFilters(string $driver, bool $fixed, bool $emulate): void
    {
        $params = ['emulate_prepares' => $emulate] + ServerDatabase::parameters($driver);
        $access = $driver === 'pgsql' ? new PgSqlPdoAccess($params) : new MySqlPdoAccess($params);
        PolicyScopeDialect::check(new PdoClient($access), $fixed);
    }
}
