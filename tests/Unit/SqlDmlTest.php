<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlDml;
use PHPUnit\Framework\TestCase;

final class SqlDmlTest extends TestCase
{
    public static function writes(): iterable
    {
        yield 'literal equals' => ["UPDATE t SET note = 'color=red' WHERE id = 1", ['note' => false]];
        yield 'literal where' => ["UPDATE t SET note = 'ok where needed', tag = 7 WHERE id = 1", ['note' => false, 'tag' => false]];
        yield 'literal' => ["UPDATE t SET note = 'standard' WHERE id = 1", ['note' => false]];
        yield 'literal returning' => ["UPDATE t SET note = 'ok returning value', tag = 7", ['note' => false, 'tag' => false]];
        yield 'case' => ["UPDATE t SET note = CASE WHEN id = 1 THEN 'ok' ELSE 'bad' END", ['note' => false]];
        yield 'comment' => ["UPDATE t SET note = 'x' /* color=red */", ['note' => false]];
        yield 'nested' => [
            'UPDATE t SET note = COALESCE((SELECT v FROM x WHERE a = 1), :v), tag = :rec.tag RETURNING id, tag',
            ['note' => false, 'tag' => 'rec.tag'],
        ];
        yield 'insert' => ['INSERT INTO t ("a,b", "a.b", "N""ote") VALUES (1, 2, 3) RETURNING id',
            ['"a,b"' => false, '"a.b"' => false, '"N""ote"' => false]];
        yield 'insert-select' => ['INSERT INTO t (note) SELECT v FROM x WHERE a = 1', ['note' => false]];
        yield 'one tuple' => [
            'INSERT INTO t (org, x) VALUES (:actor.org, /* x */ :key) ON CONFLICT (org, x) DO NOTHING RETURNING x',
            ['org' => 'actor.org', 'x' => 'key'],
        ];
        yield 'multiple tuples' => ['INSERT INTO t (x) VALUES (:a), (:b)', ['x' => false]];
        yield 'computed tuple' => ['INSERT INTO t (x) VALUES (:a + 1)', ['x' => false]];
        yield 'duplicate column' => ['INSERT INTO t (x, x) VALUES (:a, :b)', ['x' => false]];
        yield 'defaults' => ['INSERT INTO t DEFAULT VALUES', []];
        yield 'delete' => ['DELETE FROM t USING logs l WHERE t.id = l.id RETURNING id, note;', []];
        yield 'array and dollar quote' => [
            'UPDATE t SET note = $tag$ WHERE value=1, $tag$, tag = ARRAY[1,2] RETURNING id',
            ['note' => false, 'tag' => false], 'standard',
        ];
        yield 'postgres comments' => [
            "UPDATE t SET note = :n /* outer /* WHERE */ ,q=1 */ --WHERE\n, tag = :tag",
            ['note' => 'n', 'tag' => 'tag'], 'standard',
        ];
        yield 'mysql comments' => [
            "UPDATE t SET `Na``me` = 3--2, tag = :tag # WHERE ,bogus=2\n WHERE id = 1",
            ['`Na``me`' => false, 'tag' => 'tag'], 'mysql',
        ];
        yield 'sqlite' => ['UPDATE t SET [where] = :p, [a.b] = 3 RETURNING *', ['[where]' => 'p', '[a.b]' => false], 'sqlite'];
        yield 'mysql template before comment specialization' => [
            "UPDATE t SET note = #{item.where}, tag = 1 # , bogus = 2\n WHERE id = #{id}",
            ['note' => false, 'tag' => false], 'mysql',
        ];
        yield 'mysql qualified assignment' => [
            'UPDATE t AS x SET x.Note = :value WHERE x.id = :id', ['Note' => 'value'], 'mysql',
        ];
    }

    /** @dataProvider writes */
    public function testColumnTokensAndDirectBindings(string $sql, array $columns, string $mode = 'portable'): void
    {
        $facts = SqlDml::parse($sql, $mode);
        self::assertNotNull($facts);
        self::assertSame('t', $facts->table);
        self::assertSame($columns, $facts->columns);
    }

    public function testOuterTargetAndOffsetsKeepTheOriginalSpelling(): void
    {
        $sql = <<<'SQL'
            WITH a AS (SELECT 'é' FROM logs WHERE id = :other)
            UPDATE ONLY "acct.eu"."Orders" AS "T" SET "v" = :input.v
            FROM a WHERE "T".id = :id RETURNING "T".id, "T"."v";
            SQL;
        $facts = SqlDml::parse($sql, 'standard');
        self::assertNotNull($facts);
        self::assertSame('UPDATE', $facts->kind);
        self::assertSame('"acct.eu"', $facts->schema);
        self::assertSame('"Orders"', $facts->table);
        self::assertSame('"T"', $facts->alias);
        self::assertSame(['"v"' => 'input.v'], $facts->columns);
        self::assertSame(['"T"', '.', 'ID', '=', ':id'], $facts->where);
        self::assertSame(strpos($sql, 'SET '), $facts->setOffset);
        self::assertSame(strpos($sql, 'WHERE "T"'), $facts->whereOffset);
    }

    public static function ambiguousTargets(): iterable
    {
        yield ['UPDATE IGNORE t SET note = :n', 'IGNORE', 't'];
        yield ['UPDATE LOW_PRIORITY t SET note = :n', 'LOW_PRIORITY', 't'];
        yield ['UPDATE ONLY t SET note = :n', 't', 'ONLY'];
        yield ['DELETE FROM ONLY t WHERE t.id = :id', 't', 'ONLY'];
    }

    /** @dataProvider ambiguousTargets */
    public function testModifiersCanNameTablesOnAnotherDatabase(string $sql, string $pg, string $mysql): void
    {
        self::assertSame($pg, SqlDml::parse($sql, 'standard')?->table);
        self::assertSame($mysql, SqlDml::parse($sql, 'mysql')?->table);
        self::assertNull(SqlDml::parse($sql));
    }

    public static function unknown(): iterable
    {
        yield ['SELECT a FROM t'];
        yield ['WITH x AS (SELECT * FROM t) SELECT * FROM x FOR UPDATE'];
        yield ['UPDATE a, b SET a.n = :n'];
        yield ['UPDATE t SET (n, x) = (:v, :x)'];
        yield ['UPDATE t SET value = :v, RETURNING id'];
        yield ['UPDATE t SET value = :v WHERE id = 1; DELETE FROM t'];
        yield ['UPDATE t SET n = :n /*! , hidden = 3 */', 'mysql'];
        yield ['UPDATE t SET n = ARRAY[1, 2', 'standard'];
        yield ['UPDATE t SET details.note = :value', 'standard'];
        yield ['UPDATE t SET details.note = :value'];
        yield ['UPDATE t AS x SET other.note = :value', 'mysql'];
        yield ['INSERT INTO t (a, ) VALUES (1)'];
        yield ['INSERT INTO t (a, x.y) VALUES (1, 2)'];
        yield ['DELETE a FROM a JOIN t ON a.id = t.id'];
        yield ['DELETE FROM a, b USING a, b'];
    }

    /** @dataProvider unknown */
    public function testNoPartialColumnListOnUnsupportedSql(string $sql, string $mode = 'portable'): void
    {
        self::assertNull(SqlDml::parse($sql, $mode)?->columns);
    }
}
