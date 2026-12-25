<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Query\Query;
use Archetype\Query\QueryInterpolation;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SqlPostgresCompositionTest extends TestCase
{
    public function testDollarCandidatesAgreeWithTheLexerForEveryPrecedingByte(): void
    {
        foreach (['', ...array_map(chr(...), range(0, 255))] as $left) {
            $at = strlen($left);
            $starts = $left === '' || !SqlLexer::continuesIdentifier($left);
            self::assertSame($starts, SqlLexicalRules::mayHaveParameterPrefix($left . '$10', 'standard'));
            self::assertSame($starts, SqlLexer::parameterPrefix($left . '$10', $at, 'standard'));
            // A preceding $ creates a different delimiter, $$ at offset zero.
            self::assertSame($starts || $left === '$', SqlLexicalRules::mayHaveDollarQuote($left . '$тег$'));
            self::assertSame($starts ? '$тег$' : null, SqlLexicalRules::dollarDelimiter($left . '$тег$', $at));
        }
    }

    public static function continuations(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CR' => ["\r"];
        yield 'whitespace' => [" \t\f\r\n  "];
        yield 'comment' => [" -- currency\n"];
        yield 'several comments' => [" --'\r\n--second \$7\n\t"];
    }

    /** @dataProvider continuations */
    public function testEscapeModeSurvivesThroughTheLastContinuedQuote(string $gap): void
    {
        $end = <<<'SQL'
            '\'$10 :ghost ? #{hidden} ${text} -- OR \''
            SQL;
        $literal = "e'цена '$gap'в USD '$gap" . $end;
        $head = "SELECT $literal AS label, ";
        $sql = $head . ':n, $2';
        $expected = [strlen($head) => 'n', strlen($head) + 4 => '2'];
        foreach ([SqlScan::MapperParameters, SqlScan::RawParameters] as $mode) {
            self::assertSame($expected, iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
        }
        self::assertSame($expected, iterator_to_array(SqlParameters::queryParameters($sql, 'standard')));
        foreach ([SqlScan::Paths, SqlScan::Parameters] as $mode) {
            self::assertSame([strlen($head) => 'n'], iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
        }
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::TextParameters, 'standard')));
        self::assertSame($end, iterator_to_array(SqlLexer::scan($sql, SqlScan::Statement, 'standard'))[strpos($sql, $end)]);
        self::assertStringEndsWith(' AS label, :n, $2', SqlBoundaries::codeMask($sql, 'standard'));
        self::assertSame(['label' => $literal], QueryInterpolation::formatTextParams(['label' => $literal], 'raw', dialect: 'standard'));
        $query = Query::raw($head . '?', [7], SqlDialect::PgSql);
        self::assertSame($head . ':__qbr0', (string)$query);
        self::assertSame(['__qbr0' => 7], $query->getBindParams());
        $bind = [];
        $inner = new RawExpression($head . ':n', ['n' => 7], SqlDialect::PgSql);
        // A possible -- comment makes the embedding append a line break.
        self::assertSame($head . ":inner_n\n", QueryInterpolation::embedQuery($inner, 'inner_', $bind, 'standard'));
        self::assertSame(['inner_n' => 7], $bind);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('parameter');
        Query::raw($head . '?, $2', [7], SqlDialect::PgSql);
    }

    public function testTheNextIndependentStringDoesNotInheritEscapeMode(): void
    {
        foreach (["E'cost ' ", "E'cost ' /* gap */\n", "E'cost '\n, ", "E'cost ' ||\n", "'cost '\n", "nameE'cost '\n"] as $prefix) {
            $sql = $prefix . "'path\\', " . '$10, :n';
            self::assertSame([strpos($sql, '$10') => '10', strpos($sql, ':n') => 'n'],
                iterator_to_array(SqlLexer::scan($sql, SqlScan::RawParameters, 'standard')), $prefix);
        }
        $sql = "E'cost '\n'path\\', " . '$10';
        self::assertSame([strpos($sql, '$10') => '10'], iterator_to_array(SqlLexer::scan($sql, SqlScan::RawParameters, 'sqlite')));
        self::assertSame([strpos($sql, "'path") => SqlLexer::AMBIGUOUS],
            array_filter(iterator_to_array(SqlLexer::scan($sql, SqlScan::Statement, 'standard')), static fn($v) => $v === SqlLexer::AMBIGUOUS));
    }

    public function testOnlyTheSignificantLineBreakIsPreservedWhenNormalizing(): void
    {
        $literal = <<<'SQL'
            E'cost '
            '\'$10\''
            SQL;
        foreach ([$literal, "'cost '\r\n'USD'", "'cost '\n  'two  words'"] as $value) {
            $sql = " SELECT  $value   AS label,\n :n ";
            self::assertSame("SELECT $value AS label, :n", SqlFragments::normalizeSql($sql, 'standard'));
            self::assertSame("SELECT $value AS label, :n", SqlFragments::normalizeSql($sql));
        }
        foreach (['mysql', 'sqlite'] as $mode) {
            self::assertSame("'cost ' 'USD'", SqlFragments::normalizeSql("'cost '\n'USD'", $mode));
        }
    }

    public function testCompilerReportsThePositionAfterAContinuedString(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("'$2'");
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Label">
              <select id="read" resultType="array">SELECT E'price ' -- currency
            '\'$10\'' AS label, $2</select>
            </mapper>
            XML, dialect: SqlDialect::PgSql);
    }

    public function testOnlyContinuedEscapesAndNestedCommentDelimitersChangeForPdo(): void
    {
        $sql = <<<'SQL'
            SELECT E'it\'s ' -- keep \'
            '\'cost $10 :hidden ?\''
            '\\\'more\\', 'path\', $$\'$$, /* a /* b */ :unused */ :n
            SQL;
        $expected = <<<'SQL'
            SELECT E'it\'s ' -- keep \'
            '''cost $10 :hidden ?'''
            '\\''more\\', 'path\', $$\'$$, /* a    b    :unused */ :n
            SQL;
        $driver = SqlParameters::forPostgresPrepare($sql);
        self::assertSame($expected, $driver);
        self::assertSame([strpos($sql, ':n') => 'n'], iterator_to_array(SqlParameters::queryParameters($driver, 'standard')));
        self::assertSame($driver, SqlParameters::forPostgresPrepare($driver));
    }

    public static function groups(): iterable
    {
        yield 'nested if' => ['<if test="active">$<if test="wide">1</if></if>0'];
        yield 'trim' => ['<trim>$<if test="wide">1</if>0</trim>'];
        yield 'trimmed space' => ["<trim> \n $<if test=\"wide\">1</if>0</trim>"];
        yield 'trimmed comma' => ['<trim prefixOverrides=",">,$<if test="wide">1</if>0</trim>'];
        yield 'trimmed AND' => ['<trim prefixOverrides="AND">AND $<if test="wide">1</if>0</trim>'];
        yield 'trimmed before branch' => ['<trim prefixOverrides=",">, <if test="active">$<if test="wide">1</if>0</if></trim>'];
        yield 'trimmed in parent' => ['<trim prefixOverrides=","><trim>,$<if test="wide">1</if>0</trim></trim>'];
        yield 'choice' => ['<choose><when test="active">$<if test="wide">10</if></when><otherwise>1</otherwise></choose>'];
        yield 'foreach open' => ['<foreach collection="ids" open="$">10</foreach>'];
        yield 'foreach body' => ['<foreach collection="ids">$<choose><when test="item">10</when><otherwise>1</otherwise></choose></foreach>'];
    }

    /** @dataProvider groups */
    public function testOuterWordDeterminesWhetherTheGroupStartsWithAParameter(string $group): void
    {
        $compiler = new MappingCompiler();
        foreach ([SqlDialect::PgSql, null] as $dialect) {
            $xml = '<mapper namespace="Test\Prices"><select id="read" resultType="array">'
                . 'SELECT price' . $group . ' FROM t</select></mapper>';
            $compiler->validateXml($xml, dialect: $dialect);
            foreach (['', 'x + ', '<if test="useName">price</if>'] as $prefix) {
                try {
                    $compiler->validateXml(str_replace('price', $prefix, $xml), dialect: $dialect);
                    self::fail('Missing diagnostic for ' . $group);
                } catch (MappingException $error) {
                    self::assertSame('read', $error->statementId);
                    self::assertStringContainsString("uses '$", $error->getMessage());
                    self::assertStringContainsString('#{value}', $error->getMessage());
                }
            }
        }
    }

    public function testAWrapperOrSeparatorCanMakeTheNumberIndependentOfTheOuterWord(): void
    {
        $compiler = new MappingCompiler();
        foreach ([
            '<trim prefix="+">$<if test="wide">10</if></trim>',
            '<trim prefix="+" prefixOverrides=",">,$<if test="wide">10</if></trim>',
            '<trim prefixOverrides=",">x<if test="active">,$<if test="wide">10</if></if></trim>',
            '<trim prefixOverrides=",">, x + <if test="active">$<if test="wide">10</if></if></trim>',
            '<where>$<if test="wide">10</if></where>',
            '<foreach collection="ids" separator=", ">$<if test="item">10</if></foreach>',
            '<foreach collection="ids" open=" ">$<if test="item">10</if></foreach>',
            '<if test="active"> $<if test="wide">10</if></if>',
        ] as $group) {
            $xml = '<mapper namespace="Test\Prices"><select id="read" resultType="array">'
                . 'SELECT price' . $group . ' FROM t</select></mapper>';
            try {
                $compiler->validateXml($xml, dialect: SqlDialect::PgSql);
                self::fail('Missing diagnostic for ' . $group);
            } catch (MappingException $error) {
                self::assertStringContainsString("'$10'", $error->getMessage());
            }
        }
    }
}
