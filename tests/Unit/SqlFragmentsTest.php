<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlFragments;
use PHPUnit\Framework\TestCase;

final class SqlFragmentsTest extends TestCase
{
    public function testJoinPreservesATypeCastAcrossEmptyFragments(): void
    {
        self::assertSame(':id::int', SqlFragments::join([':id', ':', '', ':', 'int'], dialect: 'standard'));
        self::assertSame(':id::int', SqlFragments::join([':id:', ':', 'int'], dialect: 'standard'));
    }

    public function testSqliteNamespaceMayBeginAtTheEndOfThePreviousFragment(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('parameter');
        SqlFragments::join([':id:', ':', 'int'], dialect: 'sqlite');
    }

    public function testDollarIsPartOfASqliteIdentifierAndAtStartsAMySqlSessionVariable(): void
    {
        self::assertSame('price$usd', SqlFragments::join(['price', '$', '', 'usd'], dialect: 'sqlite'));
        self::assertSame('@amount', SqlFragments::join(['@', '', 'amount'], dialect: 'mysql'));
    }

    public function testPostgresOperatorEscapesOnlyChangeOutsideProtectedSpans(): void
    {
        $head = <<<'SQL'
            SELECT '??', "??", E'first '
            '\'??\'', /* outer /* ?? */ ?? */ 'a' -- ??
            SQL;
        $sql = $head . "\n, doc ?? 'n', " . '$t$-- ?? C:\dir \'$t$, $$??$$, $$plain$$, doc ??| keys';
        $literals = "E'-- ?? C:\\\\dir ''', E'??', " . '$$plain$$';
        self::assertSame('$$??$$', SqlFragments::postgresDollarLiteral('$$??$$'));
        self::assertSame($head . "\n, doc ?? 'n', {$literals}, doc ??| keys",
            SqlFragments::specializePostgresSql($sql, unescapeOperators: false));
        self::assertSame($head . "\n, doc ? 'n', {$literals}, doc ?| keys",
            SqlFragments::specializePostgresSql($sql, unescapeOperators: true));
    }

    /**
     * @group security
     * @dataProvider splitParameters
     */
    public function testJoinRejectsAnExtensionAcrossMultipleFragments(array $parts, string $separator = ''): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('parameter');
        SqlFragments::join($parts, $separator);
    }

    public static function splitParameters(): iterable
    {
        yield 'path' => [[':id', '.', '', 'name']];
        yield 'portable cast' => [[':id', '::int']];
        yield 'portable suffix' => [[':id', '(arg)']];
        yield 'portable numeric suffix' => [[':id', '(1)']];
        yield 'portable split cast' => [[':id:', ':', 'int']];
        yield 'separator' => [[':id', 'name'], '.'];
        yield 'literal dollar' => [[':id', '${value}']];
    }

    /** @group security */
    public function testOnlyTheCompletedWordIsCheckedAtIdentifierBoundaries(): void
    {
        self::assertSame('username', SqlFragments::join(['us', '', 'er', 'name'], identifiers: true));
        self::assertSame('u.user, u.id DESC', SqlFragments::join(['u.us', 'er, u.id DESC'], identifiers: true));
        self::assertSame('USER', SqlFragments::join(['US', 'ER']));
        self::assertSame('username', SqlFragments::join(['s', 'name'], 'er', 'u', identifiers: true));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid identifier');
        SqlFragments::join(['s', 'e'], open: 'u', close: 'r', identifiers: true);
    }

    public static function fragments(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'whitespace only' => [" \r\n\v\t\f ", ''];
        yield 'zero' => ["\t0\n", '0'];
        yield 'mysql comment only' => [" # condition omitted", '', 'mysql'];
        yield 'postgres xor' => ['a # b', 'a # b', 'standard'];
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
        self::assertSame($expected, SqlFragments::normalizeSql($source, $dialect));
    }

    public function testLongLiteralKeepsItsBytes(): void
    {
        $literal = str_repeat("a \t二  ''", 50000);
        self::assertSame("SELECT '$literal' AS text", SqlFragments::normalizeSql("SELECT \n '$literal'  AS   text"));
    }

    public function testCommentsEndBeforeTheNextSqlFragment(): void
    {
        $sql = "SELECT id -- this is not a bind #{ignored}\r\nFROM users -- another\rWHERE id = #{id} -- tail";
        self::assertSame('SELECT id FROM users WHERE id = #{id}', SqlFragments::normalizeSql(SqlFragments::stripLineComments($sql)));
    }

    public function testArithmeticWithTwoMinusSignsSurvivesMapping(): void
    {
        self::assertSame("SELECT #{id}  \n", SqlFragments::stripLineComments("SELECT #{id} # note\n", 'mysql'));
        $sql = 'SELECT 5--2 AS difference FROM users WHERE id = #{id}';
        self::assertSame($sql, SqlFragments::stripLineComments($sql));
        self::assertSame($sql . "\nAND enabled = 1", SqlClauses::appendWhereClause($sql, 'enabled = 1'));
        $json = "SELECT data #>> '{user,id}' FROM users WHERE id = :id";
        self::assertSame($json . ' AND enabled = 1', SqlClauses::appendWhereClause($json, 'enabled = 1'));
    }

    public function testDialectSpecificLineEndingsPreserveFilters(): void
    {
        foreach (['# note', '--note', '# ORDER BY id', '--ORDER BY id', '--note: FOR UPDATE', '# FOR SHARE'] as $comment) {
            $sql = "SELECT id FROM users {$comment}\nWHERE id = :id {$comment}";
            $dialect = $comment[0] === '#' ? 'mysql' : 'standard';
            $compiled = SqlFragments::normalizeSql(SqlFragments::stripLineComments($sql, $dialect));
            self::assertFalse(SqlClauses::hasTopLevelRowLock($compiled));
            self::assertSame('SELECT id FROM users WHERE id = :id AND active = 1', SqlClauses::appendWhereClause($compiled, 'active = 1'));
        }
    }

    public function testDialectOperatorsDoNotHideWhereOnTheSameLine(): void
    {
        foreach (['5 --2', 'id --num', 'id # 2', 'id # :mask', 'id # num'] as $expression) {
            $sql = "SELECT {$expression} AS result FROM users WHERE id = :id";
            $dialect = str_contains($expression, '#') ? 'standard' : 'mysql';
            self::assertSame($sql, SqlFragments::stripLineComments($sql, $dialect));
            self::assertSame($sql . "\nAND active = 1", SqlClauses::appendWhereClause($sql, 'active = 1'));
        }
    }

    public function testQuotedDashesAndBlockCommentsDoNotStartLineComments(): void
    {
        $sql = <<<'SQL'
SELECT '--', 'a''-- b', "c-- d", `e-- f`, $$--$$, $q$-- quoted$q$ /* -- hint */
SQL;
        self::assertSame($sql, rtrim(SqlFragments::stripLineComments($sql . ' -- tail')));
    }

    public function testOnlyTopLevelDisjunctionsWithinWhereNeedParentheses(): void
    {
        $start = 'SELECT a OR b FROM t WHERE ';
        $end = ' ORDER BY b OR c';
        foreach (['a OR b', 'a XOR b', 'a || b'] as $condition) {
            self::assertSame($start . "({$condition}) AND (c OR d)" . $end,
                SqlClauses::appendWhereClause($start . $condition . $end, 'c OR d'));
        }
        foreach (['(a OR b)', 'a = [OR]', "a = 'a OR b'", 'a /* OR */', 'a = :or'] as $condition) {
            self::assertSame($start . $condition . ' AND c' . $end,
                SqlClauses::appendWhereClause($start . $condition . $end, 'c', 'sqlite'));
        }
    }
}
