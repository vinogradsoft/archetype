<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;
use PHPUnit\Framework\TestCase;

final class SqlLexerTest extends TestCase
{
    public function testDriverScansReportPositionalSlotsWithoutChangingNamedParameterPlans(): void
    {
        $sql = <<<'SQL'
SELECT '?', "?2", `?`, /* ? */ ?, ?42, :id -- ?
SQL;
        foreach ([SqlScan::MapperParameters, SqlScan::RawParameters] as $view) {
            foreach (SqlLexicalRules::MODES as $mode) {
                $markers = [];
                foreach (SqlLexer::scan($sql, $view, $mode) as $offset => $name) {
                    $markers[] = $sql[$offset] . $name;
                }
                self::assertSame(['?', '?42', ':id'], $markers);
            }
            $pg = 'SELECT doc ?? :key, doc ??| ARRAY[:key], $$?$$, doc @?? :path, ???';
            self::assertSame(['key', 'key', 'path', ''], iterator_to_array(SqlLexer::scan($pg, $view, 'standard'), false));
            self::assertSame([], iterator_to_array(SqlLexer::scan('SELECT [?1], [??]', $view, 'sqlite')));
            self::assertSame([], iterator_to_array(SqlLexer::scan("SELECT 1 # ?", $view, 'mysql')));
        }
        self::assertSame(['id'], iterator_to_array(SqlLexer::scan($sql, SqlScan::Parameters, 'sqlite'), false));
    }

    public function testPortableRuntimeInputAlsoChecksForSqliteParameters(): void
    {
        $sql = <<<'SQL'
SELECT @a, $b, @1, $имя, total$usd, сумма$руб, ${field}, "@x", 'it''s $y', `@k`,
       /* @ignored */ 1 --$hidden
SQL;
        foreach ([SqlScan::MapperParameters, SqlScan::RawParameters] as $scan) {
            self::assertSame(['a', 'b', '1', 'имя'], iterator_to_array(SqlLexer::scan($sql, $scan, 'sqlite'), false));
            foreach (['standard', 'mysql'] as $mode) {
                self::assertSame([], iterator_to_array(SqlLexer::scan($sql, $scan, $mode)));
            }
        }
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::MapperParameters)));
        self::assertSame(['a', 'b', '1', 'имя', 'hidden'], iterator_to_array(
            SqlLexer::scan($sql, SqlScan::RawParameters), false,
        ));
        self::assertSame([], iterator_to_array(SqlLexer::scan('SELECT [$p], [@k]', SqlScan::MapperParameters, 'sqlite')));
        self::assertSame(['name', '$', 'x'], iterator_to_array(SqlLexer::scan(
            'SELECT #{id}, #name, :$, :x, 5 #2', SqlScan::MapperParameters, 'sqlite',
        ), false));
        self::assertSame([], iterator_to_array(SqlLexer::scan('SELECT $tag$@x :x $y$tag$', SqlScan::MapperParameters, 'standard')));
        self::assertSame(['id'], iterator_to_array(SqlLexer::scan('SELECT @a, $b, :id', SqlScan::Parameters, 'sqlite'), false));
    }

    public function testUnboundNamesRespectTheSourceOfMySqlHashComments(): void
    {
        $sql = "SELECT #{id} + :extra\n, ':ignored', :1, :имя";
        self::assertSame(['extra', '1', 'имя'], iterator_to_array(SqlLexer::scan($sql, SqlScan::MapperParameters, 'mysql'), false));
        self::assertSame(['1', 'имя'], iterator_to_array(SqlLexer::scan($sql, SqlScan::RawParameters, 'mysql'), false));
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::Parameters, 'mysql')));
    }

    public function testTemplateScansCanBeSharedOnlyWithinTheAllowedModes(): void
    {
        $pg = ['standard', 'sqlite'];
        $sql = 'INSERT INTO tags (id) VALUES (#{id}) --end #{ignored}';
        self::assertSame(['standard'], SqlLexicalRules::distinctModes($sql, $pg));
        self::assertSame(SqlLexicalRules::MODES, SqlLexicalRules::distinctModes($sql, SqlLexicalRules::MODES));
        self::assertSame(['mysql'], SqlLexicalRules::distinctModes($sql, ['mysql']));
        foreach (['[#{id}]', "E'it\\'s #{p}'", '/* a /* b */ #{p} */'] as $fragment) {
            self::assertSame($pg, SqlLexicalRules::distinctModes($fragment, $pg));
        }
    }

    public function testNestedBlocksAreOnePostgresSpanInEveryView(): void
    {
        $block = '/* внешний /* /* inner */ */ WHERE :item.offset ${field} -- fake */';
        $sql = "SELECT 1 {$block} + :item.offset";
        foreach ([SqlScan::Spans, SqlScan::Fragments] as $mode) {
            self::assertSame([9 => $block], iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
        }
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::Comments, 'standard')));
        self::assertSame(['SELECT', '?', '+', '?'], iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens, 'standard'), false));
        self::assertSame([strrpos($sql, ':') => 'item'], iterator_to_array(SqlLexer::scan($sql, SqlScan::Parameters, 'standard')));
        self::assertSame("SELECT 1 {$block} + :key", SqlParameters::replaceParamKeys($sql, ['item.offset' => 'key'], 'standard'));
        foreach (['mysql', 'sqlite', 'portable'] as $mode) {
            self::assertSame('/* внешний /* /* inner */', SqlLexer::scan($sql, SqlScan::Spans, $mode)->current());
        }
    }

    public function testAdjacentAndDeepBlockCommentsAdvanceToTheOuterEnd(): void
    {
        $many = str_repeat('/**/', 2000);
        $deep = str_repeat('/*', 2000) . str_repeat('*/', 2000);
        $offset = 0;
        foreach (SqlLexer::scan($many . $deep, SqlScan::Fragments, 'standard') as $start => $span) {
            if ($start !== $offset) {
                self::fail("Expected adjacent block at byte {$offset}, got {$start}");
            }
            $offset += strlen($span);
        }
        self::assertSame(strlen($many . $deep), $offset);
        self::assertSame([0 => SqlLexer::AMBIGUOUS],
            iterator_to_array(SqlLexer::scan(substr($deep, 0, -1), SqlScan::Fragments, 'standard')));
    }

    public function testPostgresPrepareKeepsLiteralDelimitersAndParameterOffsets(): void
    {
        $head = 'SELECT $$/* x /* y */ $tag$ */$$, \'/* a /* b */\', /* hint */ ';
        $sql = $head . "/* a /* b */ :id\n */ :n /* x /**/ ? */";
        $driver = SqlParameters::forPostgresPrepare($sql);
        self::assertSame($head . "/* a    b    :id\n */ :n /* x      ? */", $driver);
        self::assertSame(strpos($sql, ':n'), strpos($driver, ':n'));
    }

    public function testPostgresPrepareOnlyNormalizesBareCarriageReturnsEndingLineComments(): void
    {
        $head = "SELECT '--\r', \"--\r\", $$--\r$$, /* --\r */ 1 -- first\r\n";
        $sql = $head . "-- second\r, :n -- last\n";
        $driver = SqlParameters::forPostgresPrepare($sql);
        self::assertSame($head . "-- second\n, :n -- last\n", $driver);
        self::assertSame(strpos($sql, ':n'), strpos($driver, ':n'));
        self::assertSame($driver, SqlParameters::forPostgresPrepare($driver));
    }

    public function testOuterTokensRetainQualificationAndOperandPositions(): void
    {
        self::assertSame(['SELECT', 'NAME', '?', 'FROM', 'T'],
            iterator_to_array(SqlLexer::scan('SELECT name${suffix.offset} FROM t', SqlScan::Tokens), false));
        $sql = "SELECT s. /* метка */ offset, :scope.union, #{item.offset}, 'OR', 12 FROM t";
        self::assertSame([
            0 => 'SELECT', 7 => 'S', 8 => '.', strpos($sql, 'offset') => 'OFFSET',
            strpos($sql, ', :') => ',', strpos($sql, ':') => '?',
            strpos($sql, ', #') => ',', strpos($sql, '#') => '?',
            strpos($sql, ", '") => ',', strpos($sql, "'") => '?',
            strpos($sql, ', 12') => ',', strpos($sql, '12') => '?',
            strpos($sql, 'FROM') => 'FROM', strlen($sql) - 1 => 'T',
        ], iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens)));
    }

    public function testEachConsumerSeesOnlyTheTokensAtItsOwnDepth(): void
    {
        $sql = 'SELECT val_2, (SELECT :limit FROM child), :order FROM parent WHERE id = :item.id';
        self::assertSame(
            ['SELECT', 'VAL_2', ',', '(', ')', ',', '?', 'FROM', 'PARENT', 'WHERE', 'ID', '=', '?'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens), false),
        );
        self::assertSame(
            ['SELECT', 'VAL_2', ',', '(', 'SELECT', ':limit', 'FROM', 'CHILD', ')', ',', ':order',
                'FROM', 'PARENT', 'WHERE', 'ID', '=', ':item.id'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Dml), false),
        );
        self::assertSame(
            ['limit', 'order', 'item.id'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Paths), false),
        );
        self::assertSame(
            [strpos($sql, ':limit') => 'limit', strpos($sql, ':order') => 'order', strpos($sql, ':item') => 'item'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Parameters)),
        );
    }

    public function testScanningAWordNeverConsumesANeighbouringLiteralOrComment(): void
    {
        $sql = <<<'SQL'
SELECT 'WHERE', $$FROM$$, "SELECT", field1/* ORDER BY */FROM t -- WHERE
WHERE name = :name
SQL;
        self::assertSame(
            ['SELECT', '?', ',', '?', ',', '"', ',', 'FIELD1', 'FROM', 'T', 'WHERE', 'NAME', '=', '?'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens), false),
        );
        self::assertSame(
            ["'WHERE'", '$$FROM$$', '"SELECT"', '/* ORDER BY */', '-- WHERE'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Spans), false),
        );
    }

    public function testSkippingNestedValuesStillHonoursQuotesAndCommentBoundaries(): void
    {
        foreach ([
            'standard' => <<<'SQL'
:a, :b, fn($body$) $body$, '(', :c) /* a /* b */ ) */ -- )
SQL,
            'sqlite' => "id, [)], (SELECT '('), :z",
            'mysql' => ":a, `)`, fn('it\\'s )', :b) # )",
        ] as $mode => $body) {
            $sql = "SELECT id FROM t WHERE id IN ({$body}\n) LIMIT 2";
            self::assertSame(['SELECT', 'ID', 'FROM', 'T', 'WHERE', 'ID', 'IN', '(', ')', 'LIMIT', '?'],
                iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens, $mode), false));
        }
    }

    public function testAQuoteAfterABackslashDependsOnTheDialectAndOnTheStringPrefix(): void
    {
        $path = <<<'SQL'
SELECT 'C:\' AS file, :id, "a\" AS label, :id
SQL;
        self::assertSame(['id', 'id'], iterator_to_array(SqlLexer::scan($path, SqlScan::Paths, 'standard'), false));
        $escaped = <<<'SQL'
SELECT E'it\'s :hidden', e'what\'s :hidden', 'it''s :hidden', $body$':hidden'$body$, :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($escaped, SqlScan::Paths, 'standard'), false));
        $mysql = <<<'SQL'
SELECT 'it\'s :hidden', "a\" :hidden", 'a\\', :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($mysql, SqlScan::Paths, 'mysql'), false));
        $identifier = <<<'SQL'
SELECT some'c:\' AS label, :real
SQL;
        self::assertSame(['real'], iterator_to_array(SqlLexer::scan($identifier, SqlScan::Paths, 'standard'), false));
    }
}
