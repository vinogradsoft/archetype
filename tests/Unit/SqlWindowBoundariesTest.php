<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDml;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SqlWindowBoundariesTest extends TestCase
{
    public static function modes(): iterable
    {
        foreach (['standard', 'mysql', 'sqlite', 'portable'] as $mode) {
            yield $mode => [$mode];
        }
    }

    /** @dataProvider modes */
    public function testAnOrdinaryNameDoesNotConsumeTheNextClause(string $mode): void
    {
        foreach ([
            ['SELECT count(*) FROM over', 'having', 'HAVING count(*) > 0'],
            ['SELECT id FROM events AS over', 'limit', 'LIMIT 2'],
            ['SELECT id FROM (SELECT id FROM events) over', 'limit', 'LIMIT 2'],
            ['SELECT id FROM (SELECT id FROM events) over', 'offset', 'OFFSET 2'],
            ['SELECT id FROM (SELECT id FROM events) over', 'window', 'WINDOW w AS (ORDER BY id)'],
            ['SELECT id FROM events JOIN (SELECT id FROM log) over', 'window', 'WINDOW w AS (ORDER BY id)'],
            ['SELECT id FROM events window', 'window', 'WINDOW w AS (ORDER BY id)'],
            ['SELECT 1 AS over', 'offset', 'OFFSET 2'],
            ['SELECT * FROM over', 'window', 'WINDOW w AS (ORDER BY id)'],
            ['SELECT * FROM window', 'group', 'GROUP BY id'],
            ['SELECT * FROM events window', 'lock', 'LOCK IN SHARE MODE'],
            ['SELECT * FROM events window', 'fetch', 'FETCH NEXT 2 ROWS ONLY'],
            ['SELECT * FROM events window', 'offset', 'OFFSET 1'],
            ['SELECT * FROM events WHERE over', 'order', 'ORDER BY value'],
            ['SELECT * FROM events WHERE over', 'fetch', 'FETCH NEXT 1 ROW ONLY'],
            ['SELECT * FROM events AS over', 'lock', 'FOR KEY SHARE'],
            ['UPDATE events SET val = over', 'returning', 'RETURNING id'],
            ['UPDATE events SET val = s.over', 'returning', 'RETURNING id'],
            ['UPDATE events SET val = over', 'from', 'FROM others'],
        ] as [$head, $key, $tail]) {
            $sql = "$head $tail";
            $pos = SqlBoundaries::clausePositions($sql, $mode);
            self::assertSame(strlen($head) + 1, $pos[$key], $sql);
            if ($key === 'from' || $key === 'returning') {
                self::assertSame($pos[$key], SqlBoundaries::endOfSet($pos));
                self::assertSame("$head, stamp = 1 $tail", SqlClauses::appendSetAssignment($sql, 'stamp = 1', $mode));
            }
            if ($key !== 'from') {
                self::assertSame($pos[$key], SqlBoundaries::endOfWhere($pos));
                $join = str_contains($head, 'WHERE') ? 'AND' : 'WHERE';
                self::assertSame("$head $join active $tail", SqlClauses::appendWhereClause($sql, 'active', $mode));
            }
            self::assertSame($key === 'returning', SqlClauses::hasTopLevelReturning($sql, $mode));
            self::assertSame($key === 'lock', SqlClauses::hasTopLevelRowLock($sql, $mode));
        }
        $sql = 'UPDATE events SET val = over WHERE id = :k OR val = over RETURNING id';
        $pos = SqlBoundaries::clausePositions($sql, $mode);
        foreach (['set' => 'SET', 'where' => 'WHERE', 'whereDisjunction' => 'OR', 'returning' => 'RETURNING'] as $key => $word) {
            self::assertSame(strpos($sql, $word), $pos[$key]);
        }
        self::assertSame(['ID', '=', ':k', 'OR', 'VAL', '=', 'OVER'], SqlDml::parse($sql, $mode)?->where);
        self::assertSame('UPDATE events SET val = over WHERE (id = :k OR val = over) AND active RETURNING id',
            SqlClauses::appendWhereClause($sql, 'active', $mode));
    }

    /** @dataProvider modes */
    public function testWindowExpressionsAndOuterOrderHaveSeparateBoundaries(string $mode): void
    {
        foreach (['win', '"Order"', 'over', 'offset', 'window', 'lock', 'fetch'] as $name) {
            $head = "SELECT SUM(n) OVER /* sum */ $name, rank() OVER (ORDER BY n) FROM "
                . '(SELECT n, row_number() OVER (ORDER BY id) AS seq FROM log) s';
            $window = "WINDOW /* rank */ $name AS (PARTITION BY seq ORDER BY n)";
            $sql = "$head $window ORDER BY seq LIMIT 2 OFFSET 1";
            $pos = SqlBoundaries::clausePositions($sql, $mode);
            self::assertSame(strpos($sql, 'WINDOW'), $pos['window'], $sql);
            self::assertSame(strrpos($sql, 'ORDER'), $pos['order']);
            self::assertSame(strpos($sql, 'LIMIT'), $pos['limit']);
            self::assertSame(strpos($sql, 'OFFSET'), $pos['offset']);
            self::assertSame("$head WHERE active $window ORDER BY seq LIMIT 2 OFFSET 1",
                SqlClauses::appendWhereClause($sql, 'active', $mode));
            self::assertSame($sql, SqlClauses::appendPageBounds($sql, 3, 2, $mode));
            SqlClauses::assertKeysetSource("$head $window", $mode);
            self::assertSame("$head WHERE n > :last $window ORDER BY seq LIMIT 2",
                SqlClauses::applyKeyset("$head $window", 'n > :last', 'seq', 2, $mode));
        }
        foreach (['SELECT window FROM t', 'SELECT t.window FROM t', 'SELECT 1 AS window', 'SELECT * FROM t window',
            'SELECT * FROM t WINDOW name', 'SELECT * FROM t WINDOW name AS col',
        ] as $sql) {
            self::assertNull(SqlBoundaries::clausePositions($sql, $mode)['window']);
        }
    }

    /** @dataProvider modes */
    public function testFastGuardsAgreeWithTokensAndOnlyCompletePhrasesCount(string $mode): void
    {
        $prefix = 'SELECT count(*) FROM over ';
        foreach (['UNION', 'INTERSECT', 'EXCEPT'] as $operator) {
            $sql = $prefix . $operator . ' SELECT 1';
            self::assertSame(strlen($prefix), SqlBoundaries::clausePositions($sql, $mode)['setOperator']);
            self::assertTrue(SqlClauses::hasTopLevelSetOperator($sql, $mode));
            try {
                SqlClauses::assertPredicate("x = 1 $operator SELECT 1", $mode);
                self::fail($sql);
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('top-level', $error->getMessage());
            }
        }
        foreach (['ORDER BY id', 'LIMIT 1', 'OFFSET 1', 'FETCH NEXT 2 ROWS ONLY', 'UNION SELECT 1'] as $tail) {
            try {
                SqlClauses::assertKeysetSource($prefix . $tail, $mode);
                self::fail($tail);
            } catch (\RuntimeException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        foreach (['LOCK', 'LOCK IN', 'LOCK IN SHARE', 'FOR KEY', 'SHARE MODE'] as $part) {
            self::assertFalse(SqlClauses::hasTopLevelRowLock($prefix . $part, $mode));
        }
        $insert = 'INSERT INTO t (id) VALUE ROW(:a), ROW(:b) ';
        foreach (['ON CONFLICT (id) DO NOTHING', 'ON DUPLICATE KEY UPDATE id = 1'] as $suffix) {
            self::assertSame(strlen($insert), SqlBoundaries::clausePositions($insert . $suffix, $mode)['conflict']);
            self::assertSame('INSERT INTO t (id, org) VALUE ROW(:a, :org), ROW(:b, :org) ' . $suffix,
                SqlClauses::applyInsertPolicy($insert . $suffix, ['org' => ':org'], $mode));
        }
    }
}
