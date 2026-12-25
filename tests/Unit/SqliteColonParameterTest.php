<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Query\Query;
use Archetype\Query\QueryInterpolation;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SqliteColonParameterTest extends TestCase
{
    public static function names(): iterable
    {
        foreach ([':::name', ':::::name', ':::::::7', ':::цена', ':::_', ':::$sum', ':::x::part', ':::x(arg)'] as $marker) {
            yield $marker => [$marker];
        }
    }

    /** @dataProvider names */
    public function testOneDriverTokenStartsAtTheFirstColon(string $marker): void
    {
        $head = "SELECT 'цена', :name, ";
        $sql = $head . $marker . ', :n';
        $expected = [strpos($sql, ':name') => 'name', strlen($head) => substr($marker, 1), strrpos($sql, ':n') => 'n'];
        foreach (['sqlite', 'portable'] as $dialect) {
            foreach ([SqlScan::RawParameters, SqlScan::MapperParameters] as $scan) {
                self::assertSame($expected, iterator_to_array(SqlLexer::scan($sql, $scan, $dialect)));
            }
            self::assertSame($expected, iterator_to_array(SqlParameters::queryParameters($sql, $dialect)));
            self::assertSame([0 => substr($marker, 1)], iterator_to_array(SqlParameters::queryParameters($marker, $dialect)));
            self::assertSame($marker, SqlParameters::replaceParamKeys($marker, ['name' => 'changed'], $dialect));
        }
    }

    public function testOnlyAnOddRunWithANameIntroducesASqliteSlot(): void
    {
        foreach (['sqlite', 'portable'] as $mode) {
            foreach (range(1, 10) as $size) {
                $run = str_repeat(':', $size);
                $expected = $size % 2 === 1 ? [0 => substr($run, 1) . 'n'] : [];
                self::assertSame($expected, iterator_to_array(SqlParameters::queryParameters($run . 'n', $mode)));
                self::assertSame([], iterator_to_array(SqlParameters::queryParameters($run, $mode)));
                self::assertSame([], iterator_to_array(SqlParameters::queryParameters($run . ' + 1', $mode)));
            }
        }
        $sql = "SELECT ':::v', `:::z`, \":::r\", [:::col], :n /* :::path */ -- :::comment";
        self::assertSame([strpos($sql, ':n') => 'n'], iterator_to_array(SqlParameters::queryParameters($sql, 'sqlite')));
        foreach (['mysql', 'standard'] as $mode) {
            self::assertSame([], iterator_to_array(SqlParameters::queryParameters(':::name', $mode)));
        }
        self::assertSame('SELECT :__qbr0::int', (string)Query::raw('SELECT ?::int', [3], SqlDialect::PgSql));
        $query = Query::raw('SELECT ?::int', [new RawExpression(':n', ['n' => 3])], SqlDialect::PgSql);
        self::assertSame('SELECT :__qbs0_n::int', (string)$query);
        self::assertSame(['__qbs0_n' => 3], $query->getBindParams());
    }

    public static function joins(): iterable
    {
        foreach (['sqlite', 'portable'] as $mode) {
            foreach ([3, 5, 7] as $length) {
                foreach (range(1, $length) as $cut) {
                    yield "$mode $length split at $cut" => [$mode, str_repeat(':', $length), $cut];
                }
            }
        }
    }

    /** @dataProvider joins */
    public function testSplitAtEveryColon(string $mode, string $run, int $cut): void
    {
        $left = 'SELECT ' . substr($run, 0, $cut);
        $right = substr($run, $cut) . 'name';
        // A complete :name on the right already denotes a compiled input.
        $expected = $right === ':name' ? 'name' : substr($run, 1) . 'name';
        self::assertSame($expected, SqlLexer::parameterAtJoin($left, $right, $mode));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('parameter');
        SqlFragments::join([$left, '', $right], dialect: $mode);
    }

    public function testWholeAndAssembledExpressionsInContext(): void
    {
        foreach (['sqlite', 'portable'] as $mode) {
            foreach ([
                fn() => SqlFragments::join([':::name'], dialect: $mode),
                fn() => SqlFragments::join([':', '', ':', ':', 'name'], dialect: $mode),
                fn() => SqlFragments::join([':', 'name'], '::', dialect: $mode),
                fn() => SqlFragments::join(['::'], open: ':', close: 'name', dialect: $mode),
                fn() => SqlFragments::join([':::na', 'me'], dialect: $mode),
                fn() => SqlFragments::join(["SELECT '\$10', ", ':::', 'name'], dialect: $mode),
                fn() => SqlFragments::join(["SELECT ':::name', ", '$', '10'], dialect: $mode),
            ] as $join) {
                $this->rejectParameter($join);
            }
            self::assertSame("SELECT ':::name'", SqlFragments::join(['SELECT ', "':::name'"], dialect: $mode));
            self::assertSame("SELECT :n, ':::name'", SqlFragments::join(['SELECT :n, ', "':::name'"], dialect: $mode));
            self::assertSame('SELECT 1 -- :::name', SqlFragments::join(['SELECT 1 -- ', ':::', 'name'], dialect: $mode));
            self::assertNull(SqlLexer::parameterAtJoin('SELECT 1 -- :::', 'name', $mode));
            self::assertSame('::type', SqlFragments::join([':', ':', 'type'], dialect: $mode));
            self::assertSame('::::name', SqlFragments::join(['::', '', '::', 'name'], dialect: $mode));
        }
    }

    public function testNestedQueryAndBuilderKeepBindingsAndCountersOnFailure(): void
    {
        foreach ([null, SqlDialect::Sqlite] as $dialect) {
            $mode = $dialect?->lexerMode() ?? 'portable';
            $builder = Query::select('id', $dialect)->from('t')->where('id = ?', [7]);
            $ok = new RawExpression('SELECT :name + :name', [':name' => 1], $dialect);
            $bad = new RawExpression('SELECT :name + :::name', ['name' => 2], $dialect);
            $bindings = ['name' => null];
            foreach ([
                fn() => Query::select(':::name', $dialect),
                fn() => $builder->orderBy(':::name'),
                fn() => $builder->where('id = ? OR id = (?) OR id = :::name', [1, $ok]),
                fn() => $builder->having('count(*) > :::::name'),
                fn() => Query::raw('SELECT ?, :::name', [7], $dialect),
                fn() => Query::raw('SELECT ?::name', [new RawExpression(':')], $dialect),
                fn() => $builder->where('id IN (?)', [$bad]),
                fn() => Query::union($ok, $bad),
                fn() => QueryInterpolation::formatTextParams(['v' => ':::name'], 'raw', dialect: $mode),
                function () use (&$bindings, $ok, $mode) {
                    QueryInterpolation::formatTextParams(['v' => [$ok, ':::name']], 'raw', $bindings, dialect: $mode);
                },
                function () use (&$bindings, $bad, $mode) {
                    QueryInterpolation::embedQuery($bad, 'inner_', $bindings, $mode);
                },
            ] as $operation) {
                $this->rejectParameter($operation);
                self::assertSame(['name' => null], $bindings);
                self::assertSame('SELECT id FROM t WHERE id = :__qb0', (string)$builder);
                self::assertSame(['__qb0' => 7], $builder->getBindParams());
            }
            $builder->where('id = (?)', [$ok])->having('count(*) > ?', [2]);
            self::assertSame(['__qb0' => 7, '__qbs0_name' => 1, '__qb1' => 2], $builder->getBindParams());
            self::assertSame('SELECT id FROM t WHERE id = :__qb0 AND id = (SELECT :__qbs0_name + :__qbs0_name) HAVING count(*) > :__qb1', (string)$builder);
        }
    }

    private function rejectParameter(callable $operation): void
    {
        try {
            $operation();
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('parameter', $error->getMessage());
            return;
        }
        self::fail('Expected a parameter error');
    }

    public static function templates(): iterable
    {
        yield 'whole' => [':::name'];
        yield 'active after real input' => ['#{id} + :::name'];
        yield 'conditional' => ['1<if test="flag"> + :::name</if>'];
        yield 'first split' => [':<if test="flag">::name</if>'];
        yield 'last split' => [':::<if test="flag">name</if>'];
        yield 'empty branch' => [':::<if test="flag"> + 1 + </if>name'];
        yield 'many joins' => ['<trim>:</trim><trim>:</trim><trim>:</trim>name'];
        yield 'group' => ['<trim>:</trim><trim>::<if test="flag">name</if></trim>'];
        yield 'choice at end' => ['<choose><when test="flag">:::</when><otherwise>::</otherwise></choose>name'];
        yield 'choice at start' => [':<choose><when test="flag">::name</when><otherwise>::</otherwise></choose>'];
        yield 'longer choice' => ['<choose><when test="flag">:::::</when><otherwise>::::</otherwise></choose>name', ':::::name'];
        yield 'choice inside branch' => [':<if test="active"><choose><when test="flag">::name</when><otherwise>::+</otherwise></choose> + 1</if>'];
        yield 'choice inside trim' => [':<trim><choose><when test="flag">::name</when><otherwise>::+e</otherwise></choose> + 1</trim>'];
        // Only the branch made entirely of colons extends the leading colon to the final name.
        yield 'nested choice' => [
            ':<choose><when test="flag">::<choose><when test="skip">+::</when><otherwise>::::</otherwise></choose>'
                . '</when><otherwise> + 5 AS </otherwise></choose>name',
            ':::::::name',
        ];
        yield 'loop without separator' => ['<foreach collection="ids">::</foreach><trim>:</trim>name'];
        yield 'second iteration changes parity' => ['<foreach collection="ids" open=":" separator="::" close="name">:</foreach>', ':::::name'];
        yield 'trim suffix' => ['<trim suffixOverrides=",">:::,</trim>name'];
        yield 'trim prefix' => [':::<trim prefixOverrides="OR">OR name</trim>'];
        yield 'loop separator' => ['<foreach collection="ids" separator=", :::">name</foreach>'];
        yield 'loop open' => ['<foreach collection="ids" open=":::" separator=",">name</foreach>'];
        yield 'loop close' => ['<foreach collection="ids" close="name">:::</foreach>'];
        yield 'empty loop' => ['<foreach collection="ids" empty=":::name">#{item}</foreach>'];
    }

    /** @dataProvider templates */
    public function testCompilerReportsDirectAndJoinedMarkers(string $expression, string $marker = ':::name'): void
    {
        $xml = '<mapper namespace="Test\Colon"><select id="pick" resultType="array">SELECT ' . $expression . '</select></mapper>';
        foreach ([SqlDialect::Sqlite, null] as $dialect) {
            try {
                (new MappingCompiler())->compileXml($xml, dialect: $dialect);
                self::fail('Accepted active SQLite parameter in ' . $expression);
            } catch (MappingException $error) {
                self::assertSame('pick', $error->statementId);
                self::assertStringContainsString("'{$marker}'", $error->getMessage());
                self::assertStringContainsString('#{value}', $error->getMessage());
            }
        }
    }

    public function testAttributeAlsoRejectsTheDirectParameterInAutoMode(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("':::name'");
        (new MappingCompiler())->compileAttributes(SqliteColonMethods::class);
    }

    public function testGlobalFilterRejectsTheDirectParameter(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Colon" globalFilter="company = :::scope">
              <select id="pick" resultType="array">SELECT * FROM samples</select>
            </mapper>
            XML;
        foreach ([SqlDialect::Sqlite, null] as $dialect) {
            try {
                (new MappingCompiler())->compileXml($xml, dialect: $dialect);
                self::fail('Expected a diagnostic in the filter');
            } catch (MappingException $error) {
                self::assertStringContainsString("globalFilter in mapper uses ':::scope'", $error->getMessage());
            }
        }
    }

    public function testQuotedColonDoesNotMergeDialectsForQuestionMarks(): void
    {
        $sql = "SELECT ':' AS label, data ?? 'key' FROM logs";
        $xml = '<mapper namespace="Test\Colon"><select id="pick" resultType="array">' . $sql . '</select></mapper>';
        $compiler = new MappingCompiler();
        self::assertSame($sql, $compiler->validateXml($xml, dialect: SqlDialect::PgSql)->getStatement('pick')->sql);
        foreach ([SqlDialect::Sqlite, null] as $dialect) {
            try {
                $compiler->validateXml($xml, dialect: $dialect);
                self::fail('Expected SQLite to see the question marks');
            } catch (MappingException $error) {
                self::assertStringContainsString("uses '?' directly", $error->getMessage());
            }
        }
    }

    public function testDollarNameAndSubstitutionKeepDistinctBranchEdges(): void
    {
        // SQLite binds :::$, while the value following ::: in the other branch is supplied later.
        $xml = <<<'XML'
            <mapper namespace="Test\Colon" textSubstitution="raw">
              <select id="pick" resultType="array">
                SELECT :<if test="active"><choose><when test="flag">::$ + 1</when><otherwise>::${x}</otherwise></choose> + 1</if> AS n
              </select>
            </mapper>
            XML;
        foreach ([SqlDialect::Sqlite, null] as $dialect) {
            try {
                (new MappingCompiler())->compileXml($xml, dialect: $dialect);
                self::fail('Expected a diagnostic for the known driver parameter');
            } catch (MappingException $error) {
                self::assertSame('pick', $error->statementId);
                self::assertStringContainsString("':::$'", $error->getMessage());
            }
        }
    }

    public function testTrimCannotExposeAParameterByRemovingOneColon(): void
    {
        foreach ([SqlDialect::Sqlite, null] as $dialect) {
            foreach ([':', 'SQL:'] as $prefix) {
                $xml = '<mapper namespace="Test\Colon"><select id="pick" resultType="array">SELECT '
                    . '<trim prefixOverrides="' . $prefix . '">' . $prefix . ':::name</trim></select></mapper>';
                try {
                    (new MappingCompiler())->compileXml($xml, dialect: $dialect);
                    self::fail('Expected a diagnostic for the exposed parameter');
                } catch (MappingException $error) {
                    self::assertSame('pick', $error->statementId);
                    self::assertStringContainsString('prefixOverrides', $error->getMessage());
                    self::assertStringContainsString('parameter', $error->getMessage());
                }
            }
        }
    }

    public static function adjacentInputs(): iterable
    {
        yield 'direct' => ['<if test="flag">::</if>#{id}', '#{id}'];
        foreach (['n', 'n:'] as $text) {
            yield 'alternative ' . $text => [
                '::<if test="active"><choose><when test="flag">#{n}</when><otherwise>' . $text . '</otherwise></choose> + 1</if>',
                '#{n}',
            ];
        }
    }

    /** @dataProvider adjacentInputs */
    public function testDiagnosticForAnAdjacentMapperInputKeepsItsRealName(string $expression, string $input): void
    {
        $xml = '<mapper namespace="Test\Colon"><select id="pick" resultType="array">SELECT ' . $expression . '</select></mapper>';
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("Separate SQL placeholder '{$input}'");
        (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite);
    }

    public function testTrimCanStillRemoveAStandaloneColon(): void
    {
        foreach (['sqlite', 'portable'] as $mode) {
            self::assertSame(':n', SqlFragments::applyTrim(': :n', null, null, [':'], [], $mode));
        }
    }

    public function testIncludedMarkerRetainsItsSourceLocation(): void
    {
        try {
            (new MappingCompiler())->validateXml(<<<'XML'
                <mapper namespace="Test\Colon">
                  <sql id="amount">::<![CDATA[:name]]></sql>
                  <select id="pick" resultType="array">SELECT <include refid="amount"/> + #{id}</select>
                </mapper>
                XML);
            self::fail('Expected a diagnostic in the included fragment');
        } catch (MappingException $error) {
            self::assertSame('pick', $error->statementId);
            self::assertSame('amount', $error->fragmentId);
            self::assertSame(2, $error->xmlLine);
            self::assertStringContainsString("':::name'", $error->getMessage());
        }
    }
}

#[Mapper('Test\SqliteColon')]
interface SqliteColonMethods
{
    #[Select('SELECT :::name', resultType: 'array')]
    public function pick(): array;
}
