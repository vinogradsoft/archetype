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
final class SqlPostgresParameterTest extends TestCase
{
    public static function markers(): iterable
    {
        foreach (['$1', '$2', '$10', '$0', '$001'] as $marker) {
            yield $marker => [$marker];
        }
    }

    /** @dataProvider markers */
    public function testOnlyDriverScansReportNumberedSlotsAtTheirByteOffsets(string $marker): void
    {
        $prefix = 'SELECT цена$1, ';
        foreach (['', $prefix, $prefix . ':id + '] as $head) {
            $sql = $head . $marker;
            $expected = str_contains($head, ':') ? [strlen($prefix) => 'id'] : [];
            foreach ([SqlScan::Parameters, SqlScan::Paths] as $mode) {
                self::assertSame($expected, iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
            }
            $expected[strlen($head)] = substr($marker, 1);
            foreach ([SqlScan::RawParameters, SqlScan::MapperParameters] as $mode) {
                self::assertSame($expected, iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
            }
            self::assertSame($expected, iterator_to_array(SqlParameters::queryParameters($sql, 'standard')));
        }
    }

    public function testProtectedSpansAndUnquotedNamesDoNotIntroduceParameters(): void
    {
        $sql = <<<'SQL'
            SELECT 'it''s $1', E'a\'$2', "$10", $$ $1 $$, $метка$ $2 $метка$, a1$10, цена$1, x$$1,
              /* outer /* $2 */ $1 */ (ARRAY[1,2])[1:2], :id::int, :id --$10
            SQL;
        $expected = [strpos($sql, ':id') => 'id', strrpos($sql, ':id') => 'id'];
        foreach ([SqlScan::MapperParameters, SqlScan::RawParameters] as $mode) {
            self::assertSame($expected, iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
        }
        $query = Query::raw('SELECT ?::jsonb ?? ?, price$10, $$ $1 $$', ['{}', 'k'], SqlDialect::PgSql);
        self::assertSame('SELECT :__qbr0::jsonb ?? :__qbr1, price$10, $$ $1 $$', (string)$query);
        self::assertSame(['__qbr0' => '{}', '__qbr1' => 'k'], $query->getBindParams());
    }

    public function testLaterMarkersRetainTheirOffsetsAfterAProtectedSpan(): void
    {
        foreach (['/* $1 */', '/* $2 */ /* a /* b */ $1 */', '$$ $1 $$', '$тег$ $2 $тег$', "--$10\n", 'cost$1'] as $span) {
            $sql = 'SELECT ' . $span . ' + $10::int + ? + $2 + :n';
            $expected = [strpos($sql, '$10::') => '10', strpos($sql, '?') => '', strrpos($sql, '$2') => '2', strpos($sql, ':n') => 'n'];
            foreach ([SqlScan::MapperParameters, SqlScan::RawParameters] as $mode) {
                self::assertSame($expected, iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
            }
            self::assertSame($expected, iterator_to_array(SqlParameters::queryParameters($sql, 'standard')));
        }
    }

    /** @dataProvider markers */
    public function testQueryAndInterpolationRejectSlotsAtomically(string $marker): void
    {
        $pg = SqlDialect::PgSql;
        $query = Query::select('id', $pg)->from('t')->where('id = ?', [7]);
        $inner = new RawExpression('SELECT :n + :n', [':n' => 4], $pg);
        $invalid = new RawExpression('SELECT :n + ' . $marker, ['n' => 5], $pg);
        $bind = ['existing' => null];
        foreach ([
            fn() => Query::select($marker, $pg),
            fn() => $query->orderBy($marker),
            fn() => $query->where('id = ? OR id = (?) OR id = ' . $marker, [8, $inner]),
            fn() => $query->having('count(*) > ' . $marker),
            fn() => $query->where('id IN (?)', [$invalid]),
            fn() => Query::raw('SELECT ?, ' . $marker, [1], $pg),
            fn() => Query::union($inner, $invalid),
            fn() => QueryInterpolation::formatTextParams(['x' => $marker], 'raw', dialect: 'standard'),
            function () use (&$bind, $inner, $marker) {
                QueryInterpolation::formatTextParams(['x' => [$inner, $marker]], 'raw', $bind, dialect: 'standard');
            },
            function () use (&$bind, $invalid) {
                QueryInterpolation::embedQuery($invalid, 'nested_', $bind, 'standard');
            },
        ] as $index => $operation) {
            try {
                $operation();
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                self::assertSame(['existing' => null], $bind);
                self::assertSame('SELECT id FROM t WHERE id = :__qb0', (string)$query);
                self::assertSame(['__qb0' => 7], $query->getBindParams());
                continue;
            }
            self::fail("Accepted $marker at operation $index");
        }
        $query->where('id = (?)', [$inner])->having('count(*) > ?', [2]);
        self::assertSame('SELECT id FROM t WHERE id = :__qb0 AND id = (SELECT :__qbs0_n + :__qbs0_n) HAVING count(*) > :__qb1', (string)$query);
        self::assertSame(['__qb0' => 7, '__qbs0_n' => 4, '__qb1' => 2], $query->getBindParams());
    }

    public function testOtherProfilesKeepTheirOwnDollarRules(): void
    {
        foreach ([SqlDialect::MariaDb, SqlDialect::MySql] as $target) {
            self::assertSame('SELECT $1 FROM t ORDER BY $10', (string)Query::select('$1', $target)->from('t')->orderBy('$10'));
            self::assertSame('SELECT $10', SqlFragments::join(['SELECT $', '1', '0'], dialect: $target->lexerMode()));
            self::assertSame(['v' => '$1'], QueryInterpolation::formatTextParams(['v' => '$1'], 'raw', dialect: $target->lexerMode()));
            $xml = '<mapper namespace="Test\Prices"><select id="pick" resultType="array">SELECT $1 FROM t</select></mapper>';
            self::assertSame('SELECT $1 FROM t', (new MappingCompiler())->compileXml($xml, dialect: $target)->select('pick')->sql->primary->sql);
        }
        foreach (['portable', 'sqlite'] as $mode) {
            self::assertSame([0 => '10', 5 => 'value'], iterator_to_array(SqlParameters::queryParameters('$10, $value, x$2', $mode)));
        }
        self::assertSame([], iterator_to_array(SqlParameters::queryParameters('$value, x$2', 'standard')));
    }

    public function testNestedQueryCannotSupplyTheFirstDigitOfASlot(): void
    {
        $query = Query::select('id', SqlDialect::PgSql)->from('t');
        $one = new RawExpression('1');
        try {
            $query->where('id = $?', [$one]);
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('parameter', $error->getMessage());
            $query->where('id = ?', [$one]);
            self::assertSame('SELECT id FROM t WHERE id = 1', (string)$query);
            self::assertSame([], $query->getBindParams());
            return;
        }
        self::fail('Unexpected numbered slot');
    }

    public static function splitNumbers(): iterable
    {
        yield 'first digit' => ['SELECT $', '1'];
        yield 'two digits' => ['+$', '10'];
        yield 'extension' => ['SELECT $1', '0::int'];
        yield 'later digits' => ['SELECT $12', '34'];
    }

    /** @dataProvider splitNumbers */
    public function testNumberCannotChangeAtAJoin(string $left, string $right): void
    {
        foreach (['standard', 'portable'] as $mode) {
            self::assertNotNull(SqlLexer::parameterAtJoin($left, $right, $mode));
            try {
                SqlFragments::join([$left, '', $right], dialect: $mode);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                continue;
            }
            self::fail('Expected a rejected join in ' . $mode);
        }
    }

    public function testIdentifierDigitsSurviveMultipleJoins(): void
    {
        foreach (['standard', 'portable', 'sqlite', 'mysql'] as $mode) {
            self::assertSame('price$10', SqlFragments::join(['price', '$', '', '1', '0'], dialect: $mode));
            self::assertSame('price$10', SqlFragments::join(['price', '$1', '', '0'], dialect: $mode));
            self::assertSame('цена$10', SqlFragments::join(['цена$1', '0'], dialect: $mode));
        }
        self::assertSame('SELECT $tag$ $1 $tag$::text', SqlFragments::join(['SELECT $tag$ $1 $tag$', '::text'], dialect: 'standard'));
    }

    public function testLineCommentAtAJoinDoesNotCreateASlot(): void
    {
        foreach ([['SELECT 1 -- $', '10'], ['SELECT 1 -- $1', '0'], ['SELECT 1 -- ', '$', '10']] as $parts) {
            self::assertSame('SELECT 1 -- $10', SqlFragments::join($parts, dialect: 'standard'));
        }
        foreach (["-- note\nSELECT $", "SELECT '--', $", 'SELECT $$--$$, $1'] as $left) {
            self::assertNotNull(SqlLexer::parameterAtJoin($left, '1', 'standard'));
        }
    }

    public static function templates(): iterable
    {
        yield 'only marker' => ['$1', '$1'];
        yield 'repeated input' => ['#{id} + $2 + #{id}', '$2'];
        yield 'conditional' => ['1<if test="a"> + $10</if>', '$10'];
        yield 'split' => ['$<if test="a">10</if>', '$10'];
        yield 'omitted' => ['$<if test="a"> + </if>2', '$2'];
        yield 'choice' => ['<choose><when test="a">n$</when><otherwise>$</otherwise></choose>1', '$1'];
        yield 'optional prefix before dollar' => ['7 + <if test="a">x</if><trim>$</trim>1', '$1'];
        yield 'delimiter' => ['<foreach collection="ids" separator=", $">10</foreach>', '$10'];
        yield 'loop body' => ['<foreach collection="ids" separator=",">#{item} + $2</foreach>', '$2'];
        yield 'empty' => ['<foreach collection="ids" empty="$1">#{item}</foreach>', '$1'];
        yield 'first item' => ['<foreach collection="ids" open="$">10</foreach>', '$10'];
        yield 'last item' => ['<foreach collection="ids" separator=", " close="10">$</foreach>', '$10'];
        yield 'empty loop' => ['$<foreach collection="ids" separator="," close=" "> + #{item}</foreach>2', '$2'];
        yield 'many optional edges' => ['$' . str_repeat('<if test="a"> + 1 </if>', 64) . '10', '$10'];
        yield 'index' => ['(ARRAY[1,2])[$2]', '$2'];
        yield 'trim' => ['<trim suffixOverrides=",">$,</trim>2', '$2'];
    }

    public function testStatementPartsEnforceTheSameRuleAndIdentifyTheirSource(): void
    {
        $compiler = new MappingCompiler();
        foreach ([
            'globalFilter' => '<select id="pick" resultType="array" globalFilter="tenant_id = $1">SELECT id FROM t</select>',
            "attribute 'separator'" => '<select id="pick" resultType="array">SELECT <foreach collection="ids" separator=", $1, ">#{item}</foreach></select>',
            "attribute 'prefix'" => '<select id="pick" resultType="array">SELECT <trim prefix="$1 +">1</trim></select>',
            'Mapper SQL' => '<insert id="pick">INSERT INTO t VALUES (1)<selectKey>SELECT $1</selectKey></insert>',
            'upsert' => '<insert id="pick" upsert="pg" upsertConflict="id">INSERT INTO t(id) VALUES ($1)</insert>',
        ] as $context => $body) {
            $xml = '<mapper namespace="Test\Numbers">' . $body . '</mapper>';
            try {
                $compiler->compileXml($xml, dialect: SqlDialect::PgSql);
                self::fail('Expected rejection in ' . $context);
            } catch (MappingException $error) {
                self::assertSame('pick', $error->statementId);
                self::assertStringContainsString("'$1'", $error->getMessage());
                self::assertStringContainsString($context === 'upsert' ? 'Mapper SQL' : $context, $error->getMessage());
            }
        }
        $mysql = '<mapper namespace="Test\Numbers"><insert id="save" upsert="mysql" upsertConflict="id">'
            . 'INSERT INTO t(id) VALUES ($1)</insert></mapper>';
        self::assertStringContainsString('VALUES ($1)', $compiler->compileXml($mysql)->dml('save')->sql->primary->sql);
    }

    /** @dataProvider templates */
    public function testTemplateDiagnosticsIdentifyTheActiveMarker(string $expression, string $marker): void
    {
        foreach ([SqlDialect::PgSql, null] as $dialect) {
            $xml = '<mapper namespace="Test\Numbers"><select id="pick" resultType="array">SELECT ' . $expression . '</select></mapper>';
            try {
                (new MappingCompiler())->compileXml($xml, dialect: $dialect);
                self::fail('Unexpected driver parameter in ' . $expression);
            } catch (MappingException $error) {
                self::assertSame('pick', $error->statementId);
                self::assertStringContainsString("'$marker'", $error->getMessage());
                self::assertStringContainsString('#{value}', $error->getMessage());
                self::assertStringNotContainsString('--dialect pg', $error->getMessage());
                if ($dialect === SqlDialect::PgSql) {
                    self::assertStringNotContainsString('SQLite', $error->getMessage());
                }
            }
        }
    }

    public function testIncludeReportsTheLocationOfTheMarker(): void
    {
        try {
            (new MappingCompiler())->validateXml(<<<'XML'
                <mapper namespace="Test\Numbers">
                  <sql id="bad">$<![CDATA[10]]></sql>
                  <select id="pick" resultType="array">SELECT <include refid="bad"/> + #{id}</select>
                </mapper>
                XML, dialect: SqlDialect::PgSql);
            self::fail('Expected the marker in the included SQL');
        } catch (MappingException $error) {
            self::assertSame('pick', $error->statementId);
            self::assertSame('bad', $error->fragmentId);
            self::assertSame(2, $error->xmlLine);
            self::assertStringContainsString("'$10'", $error->getMessage());
        }
    }

    public function testSubstitutionCannotHideAnIndependentLiteralEdge(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage("'$10'");
        (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\NumberEdges" textSubstitution="raw">
              <select id="pick" resultType="array">
                SELECT <choose><when test="flag">${name}$</when><otherwise>100 + $</otherwise></choose>10
              </select>
            </mapper>
            XML, dialect: SqlDialect::PgSql);
    }

    public function testAttributeAndHybridInputsAreCheckedBeforePlanning(): void
    {
        $compiler = new MappingCompiler();
        foreach ([
            fn() => $compiler->validateAttributes(PostgresNumberMethods::class, SqlDialect::PgSql),
            fn() => $compiler->compileAttributes(PostgresNumberMethods::class, SqlDialect::PgSql),
            fn() => $compiler->compileXml('<mapper namespace="Test\Numbers"/>', PostgresNumberMethods::class,
                hybrid: new Mapper('Test\Numbers'), dialect: SqlDialect::PgSql),
        ] as $build) {
            try {
                $build();
                self::fail('Expected a direct slot in the attribute');
            } catch (MappingException $error) {
                self::assertStringContainsString(PostgresNumberMethods::class . '::pick()', $error->getMessage());
                self::assertStringContainsString("'$2'", $error->getMessage());
            }
        }
    }
}

#[Mapper('Test\Numbers')]
interface PostgresNumberMethods
{
    #[Select('SELECT #{id} <if test="id != null"> + $2</if>')]
    public function pick(int $id): array;
}
