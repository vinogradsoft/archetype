<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\Runtime\SqlHelper;
use PHPUnit\Framework\TestCase;

final class SqlHelperWhitespaceTest extends TestCase
{
    public static function fragments(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'whitespace only' => [" \r\n\v\t\f ", ''];
        yield 'zero' => ["\t0\n", '0'];
        yield 'dollar quoted literals' => [
            'SELECT   $$two  words$$,   $tag$he  said "hello"$tag$   AS   label',
            'SELECT $$two  words$$, $tag$he  said "hello"$tag$ AS label',
        ];
        yield 'quote inside block comment' => [
            "SELECT   /* don't  change */   'two  words'   AS   label",
            "SELECT /* don't  change */ 'two  words' AS label",
        ];
        yield 'whitespace across tokens' => ["  SELECT\f\v*\r\n  FROM\tt ", 'SELECT * FROM t'];
        yield 'quoted whitespace' => [
            " \tSELECT   'a  b\tc',\n\"é  f\",  `g \nh`   FROM   t ",
            "SELECT 'a  b\tc', \"é  f\", `g \nh` FROM t",
        ];
        yield 'doubled delimiters' => [
            " SELECT  'a''  b',  \"c\"\"  d\",  `e``  f`  AS  x",
            "SELECT 'a''  b', \"c\"\"  d\", `e``  f` AS x",
        ];
        yield 'backslash in strings' => [
            " SELECT   'a\\'  b', \t \"c\\\"  d\",  'e\\\\'   AS  x",
            "SELECT 'a\\'  b', \"c\\\"  d\", 'e\\\\' AS x",
            'mysql',
        ];
        yield 'backslash before closing backtick' => ["`a\\`  AS   b", "`a\\` AS b"];
        yield 'adjacent delimiters' => ["'one'\"two   three\"`four   five`  x", "'one'\"two   three\"`four   five` x"];
        yield 'unfinished fragment' => ["\n WHERE   x = 'a   b\\", "WHERE x = 'a   b\\"];
        yield 'binary and non-breaking spaces' => ["\0a\0  b\u{a0}c\0", "a\0 b\u{a0}c"];
    }

    /** @dataProvider fragments */
    public function testNormalizeSql(string $source, string $expected, string $dialect = 'portable'): void
    {
        self::assertSame($expected, SqlHelper::normalizeSql($source, $dialect));
    }

    public function testLongLiteralKeepsItsBytes(): void
    {
        $literal = str_repeat("a \t二  ''", 50000);
        self::assertSame("SELECT '$literal' AS text", SqlHelper::normalizeSql("SELECT \n '$literal'  AS   text"));
    }

    public function testCommentsEndBeforeTheNextSqlFragment(): void
    {
        $sql = "SELECT id -- this is not a bind #{ignored}\r\nFROM users -- another\rWHERE id = #{id} -- tail";
        self::assertSame('SELECT id FROM users WHERE id = #{id}', SqlHelper::normalizeSql(SqlHelper::stripLineComments($sql)));
    }

    public function testArithmeticWithTwoMinusSignsSurvivesMapping(): void
    {
        self::assertSame("SELECT #{id}  \n", SqlHelper::stripLineComments("SELECT #{id} # note\n", 'mysql'));
        $sql = 'SELECT 5--2 AS difference FROM users WHERE id = #{id}';
        self::assertSame($sql, SqlHelper::stripLineComments($sql));
        self::assertSame($sql . "\nAND enabled = 1", SqlHelper::appendWhereClause($sql, 'enabled = 1'));
        $json = "SELECT data #>> '{user,id}' FROM users WHERE id = :id";
        self::assertSame($json . ' AND enabled = 1', SqlHelper::appendWhereClause($json, 'enabled = 1'));
    }

    public function testDialectSpecificLineEndingsPreserveFilters(): void
    {
        foreach (['# note', '--note', '# ORDER BY id', '--ORDER BY id', '--note: FOR UPDATE', '# FOR SHARE'] as $comment) {
            $sql = "SELECT id FROM users {$comment}\nWHERE id = :id {$comment}";
            $dialect = $comment[0] === '#' ? 'mysql' : 'standard';
            $compiled = SqlHelper::normalizeSql(SqlHelper::stripLineComments($sql, $dialect));
            self::assertFalse(SqlHelper::hasTopLevelRowLock($compiled));
            self::assertSame('SELECT id FROM users WHERE id = :id AND active = 1', SqlHelper::appendWhereClause($compiled, 'active = 1'));
        }
    }

    public function testDialectOperatorsDoNotHideWhereOnTheSameLine(): void
    {
        foreach (['5 --2', 'id --num', 'id # 2', 'id # :mask', 'id # num'] as $expression) {
            $sql = "SELECT {$expression} AS result FROM users WHERE id = :id";
            $dialect = str_contains($expression, '#') ? 'standard' : 'mysql';
            self::assertSame($sql, SqlHelper::stripLineComments($sql, $dialect));
            self::assertSame($sql . "\nAND active = 1", SqlHelper::appendWhereClause($sql, 'active = 1'));
        }
    }

    public function testQuotedDashesAndBlockCommentsDoNotStartLineComments(): void
    {
        $sql = <<<'SQL'
SELECT '--', 'a''-- b', "c-- d", `e-- f`, $$--$$, $q$-- quoted$q$ /* -- hint */
SQL;
        self::assertSame($sql, rtrim(SqlHelper::stripLineComments($sql . ' -- tail')));
    }
}
