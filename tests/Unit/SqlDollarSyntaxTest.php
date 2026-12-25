<?php
declare(strict_types=1);

namespace Test\Unit;

use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Query\Query;
use Archetype\Sql\SqlBoundaries;
use Archetype\Sql\SqlClauses;
use Archetype\Sql\SqlDialect;
use Archetype\Sql\SqlDml;
use Archetype\Sql\SqlFragments;
use Archetype\Sql\SqlLexer;
use Archetype\Sql\SqlLexicalRules;
use Archetype\Sql\SqlParameters;
use Archetype\Sql\SqlScan;
use PHPUnit\Framework\TestCase;

/** @group security */
final class SqlDollarSyntaxTest extends TestCase
{
    public static function delimiters(): iterable
    {
        foreach (['$$', '$q$', '$_tag2$', '$текст$', '$É2_元$'] as $delimiter) {
            yield $delimiter => [$delimiter];
        }
    }

    /** @dataProvider delimiters */
    public function testPostgresViewsHaveOneBoundary(string $delimiter): void
    {
        $literal = $delimiter . 'body  :ignored WHERE -- not a comment ${hidden} #{also} ' . $delimiter;
        $sql = 'SELECT ' . $literal . ' AS label FROM t WHERE n = :real';
        self::assertTrue(SqlLexicalRules::variesOnMySql($sql));
        self::assertTrue(SqlLexicalRules::variesOnSqlite($sql));
        self::assertTrue(SqlLexicalRules::hasVariableSpans($sql));
        foreach ([['standard', 'sqlite'], ['standard', 'mysql'], SqlLexicalRules::MODES] as $profiles) {
            self::assertSame($profiles, SqlLexicalRules::distinctModes($sql, $profiles));
        }
        foreach ([SqlScan::Fragments, SqlScan::Spans, SqlScan::Statement] as $mode) {
            self::assertSame([7 => $literal], iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
        }
        foreach ([SqlScan::RawParameters, SqlScan::MapperParameters, SqlScan::Parameters, SqlScan::Paths] as $mode) {
            self::assertSame([strrpos($sql, ':real') => 'real'], iterator_to_array(SqlLexer::scan($sql, $mode, 'standard')));
        }
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::TextParameters, 'standard')));
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::Comments, 'standard')));
        self::assertSame(strrpos($sql, 'WHERE'), SqlBoundaries::clausePositions($sql, 'standard')['where']);
        self::assertSame($sql, SqlFragments::normalizeTemplate($sql, null));
        self::assertSame($sql, SqlFragments::normalizeTemplate($sql, 'standard'));
        $update = 'UPDATE t SET a = ' . $literal . ', b = :value WHERE id = :k';
        self::assertSame(['a' => false, 'b' => 'value'], SqlDml::parse($update, 'standard')?->columns);
        self::assertSame($sql . "\nAND enabled", SqlClauses::appendWhereClause($sql, 'enabled', 'standard'));
        $this->expectExceptionMessage('known dialect');
        SqlBoundaries::assertPortable($sql, 'read');
    }

    public function testBoundaryCaseAndPartialTemplates(): void
    {
        foreach (['id$tag$', 'цена$имя$', '$1$', 'a$$', '$bad-tag$', 'price$usd'] as $name) {
            self::assertFalse(SqlLexicalRules::variesOnMySql($name), $name);
            self::assertFalse(SqlLexicalRules::variesOnSqlite($name), $name);
            self::assertSame([], iterator_to_array(SqlLexer::scan($name, SqlScan::Statement, 'standard')));
        }
        $open = 'SELECT $Тэг$two   words$тэг$';
        self::assertSame([7 => SqlLexer::AMBIGUOUS], iterator_to_array(SqlLexer::scan($open, SqlScan::Statement, 'standard')));
        self::assertSame($open, SqlFragments::normalizeSql($open));
        self::assertSame($open, SqlFragments::normalizeTemplate($open, null));
        SqlBoundaries::assertPortable("SELECT '" . '$tag$' . "' /* " . '$д$' . " */", 'read');
        $this->expectExceptionMessage('ambiguous');
        SqlClauses::appendWhereClause($open, 'ok', 'standard');
    }

    public function testMySqlFamilyNamesDoNotOpenPostgresStrings(): void
    {
        $sql = 'SELECT $limit$ FROM tags WHERE $a$ = :n OR $a$ = :n LIMIT 3';
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::Statement, 'mysql')));
        self::assertSame(['SELECT', '$LIMIT$', 'FROM', 'TAGS', 'WHERE', '$A$', '=', '?', 'OR', '$A$', '=', '?', 'LIMIT', '?'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::Tokens, 'mysql'), false));
        self::assertSame(['n', 'n'], iterator_to_array(SqlLexer::scan($sql, SqlScan::Paths, 'mysql'), false));
        self::assertSame(['n' => ['n__dup2']], SqlParameters::planNamedPlaceholders($sql)['bindings']);
        self::assertSame('SELECT $limit$ FROM tags WHERE ($a$ = :n OR $a$ = :n) AND enabled LIMIT 3',
            SqlClauses::appendWhereClause($sql, 'enabled', 'mysql'));
        self::assertSame(['# note'], iterator_to_array(SqlLexer::scan('$a$ # note' . "\n" . '$a$', SqlScan::Comments, 'mysql'), false));
        $dml = SqlDml::parse('UPDATE $tag$ SET n = $a$, v = :val WHERE $a$ = :n', 'mysql');
        self::assertSame('$tag$', $dml?->table);
        self::assertSame(['n' => false, 'v' => 'val'], $dml->columns);
        self::assertSame(['$A$', '=', ':n'], $dml->where);
        self::assertSame(['__qb0' => 1, '__qb1' => 2],
            Query::select('id', SqlDialect::MariaDb)->from('t')->where('$a$ = ? OR $a$ = ?', [1, 2])->getBindParams());
    }

    public function testSqliteParametersAreNotQuotedSpansOrClauses(): void
    {
        $sql = 'SELECT $tag$, $x::ns(arg), ${col}, price$usd, $limit FROM t WHERE id = :id';
        self::assertSame([], iterator_to_array(SqlLexer::scan($sql, SqlScan::Statement, 'sqlite')));
        self::assertSame(['tag$', 'x::ns(arg)', 'limit', 'id'],
            iterator_to_array(SqlLexer::scan($sql, SqlScan::MapperParameters, 'sqlite'), false));
        self::assertSame(['col'], iterator_to_array(SqlLexer::scan($sql, SqlScan::TextParameters, 'sqlite'), false));
        self::assertNull(SqlBoundaries::clausePositions($sql, 'sqlite')['limit']);
        self::assertSame('SELECT 1 WHERE n = $limit AND enabled',
            SqlClauses::appendWhereClause('SELECT 1 WHERE n = $limit', 'enabled', 'sqlite'));
    }

    public function testMandatoryCompositionRequiresKnownDollarSyntax(): void
    {
        foreach (['SELECT $a$ FROM t', 'SELECT $é$label$é$ FROM t', 'SELECT $$abc$$ FROM t'] as $sql) {
            try {
                SqlClauses::appendWhereClause($sql, 'enabled');
                self::fail('Missing dialect for ' . $sql);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('dialect', $error->getMessage());
            }
        }
    }

    public function testFixedMySqlInputsAreActive(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Tests\DollarIds" tenantParam="org" tenantColumn="tenant_id">
              <select id="pick" resultType="array">
                SELECT id FROM t WHERE $tag$ = #{a} OR $tag$ = #{b} LIMIT 2
              </select>
              <select id="dynamic" resultType="array">
                SELECT id FROM t <where><if test="both">$tag$ = #{a} OR $tag$ = #{b}</if></where>
              </select>
            </mapper>
            XML;
        foreach ([SqlDialect::MariaDb, SqlDialect::MySql] as $dialect) {
            $mapper = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
            $pick = $mapper->select('pick')->sql->primary;
            self::assertSame('SELECT id FROM t WHERE ($tag$ = :a OR $tag$ = :b) AND tenant_id = :org LIMIT 2', $pick->sql);
            self::assertSame(['a' => 'a', 'b' => 'b', 'org' => 'org'], $pick->bindings);
            self::assertSame('mysql', $mapper->select('dynamic')->sql->primary->lexerMode);
        }
        // An unrestricted mapper would contain a direct SQLite parameter.
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('SQLite');
        (new MappingCompiler())->compileXml($xml);
    }

    public function testCompoundSqlStillRequiresAFilterInEachBranch(): void
    {
        foreach (['mysql', 'sqlite'] as $mode) {
            self::assertTrue(SqlClauses::hasTopLevelSetOperator('SELECT $tag$ FROM t UNION SELECT $tag$ FROM s', $mode));
        }
        $this->expectExceptionMessage('top-level UNION');
        SqlClauses::appendWhereClause('SELECT $a$ FROM t UNION SELECT $a$ FROM s', 'enabled', 'mysql');
    }
}
