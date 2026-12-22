<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlBoundUpdate;
use PHPUnit\Framework\TestCase;

final class SqlBoundUpdateTest extends TestCase
{
    public function testOnlyIdentifiersAreCaseFoldedAndOrdinaryCommentsDoNotIntroduceClauses(): void
    {
        $update = SqlBoundUpdate::parse(<<<'SQL'
            update Stations set degrees_c = :station__temperature, name = :stationName
            /* WHERE id = :other */ WHERE station_id = :stationId AND region_id = :regionId;
            SQL);
        self::assertNotNull($update);
        self::assertSame('Stations', $update->table);
        self::assertSame(['DEGREES_C' => 'station__temperature', 'NAME' => 'stationName'], $update->assignments);
        self::assertSame(['STATION_ID' => 'stationId', 'REGION_ID' => 'regionId'], $update->predicates);
        self::assertTrue($update->matchesRead('SELECT * FROM Stations WHERE station_id = :id'));
        self::assertTrue($update->matchesRead('select name, region_id, degrees_c, station_id from Stations order by name'));
        self::assertFalse($update->matchesRead('SELECT * FROM stations'));
        self::assertFalse($update->matchesRead('SELECT station_id, region_id, name, degrees_c, CURRENT_TIMESTAMP FROM Stations'));
        self::assertFalse($update->matchesRead('SELECT name, station_id, degrees_c FROM Stations'));
        self::assertFalse($update->matchesRead('SELECT * FROM Stations JOIN regions USING (region_id)'));
        self::assertFalse($update->matchesRead('SELECT * FROM Stations WHERE station_id = :id; SELECT * FROM archive'));
    }

    public static function ambiguousStatements(): iterable
    {
        $sql = 'UPDATE users SET name = :name WHERE id = :id';
        yield 'SQL value as a predicate' => ['UPDATE users SET name = :name WHERE TRUE = :id'];
        yield 'incomplete comparison' => [$sql . ' AND'];
        yield 'second predicate on the same column' => [$sql . ' AND ID = :other'];
        yield 'ambiguous comment' => [$sql . ' /*'];
        yield 'executable comment' => [$sql . ' /*! OR id = 2 */'];
        yield 'nested comment' => [$sql . ' /* /* */ */'];
        yield 'another statement' => [$sql . '; DELETE FROM users'];
        yield 'unbound assignment' => ["UPDATE users SET name = ':name' WHERE id = :id"];
        yield 'subquery' => ['UPDATE users SET name = (SELECT name FROM other) WHERE id = :id'];
        yield 'assignment repeated' => ['UPDATE users SET name = :name, NAME = :other WHERE id = :id'];
        yield 'qualified table' => ['UPDATE other.users SET name = :name WHERE id = :id'];
        yield 'quoted identifier' => ['UPDATE "users" SET name = :name WHERE id = :id'];
    }

    /** @dataProvider ambiguousStatements */
    public function testCannotUseAPartialParseAsProof(string $sql): void
    {
        self::assertNull(SqlBoundUpdate::parse($sql));
    }
}
