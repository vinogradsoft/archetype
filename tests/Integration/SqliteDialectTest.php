<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\SqlDialect;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Query\RawExpression;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class SqliteDialectTest extends TestCase
{
    public static function modes(): iterable
    {
        yield 'automatic' => [null, 'BracketAuto'];
        yield 'fixed' => [SqlDialect::Sqlite, 'BracketFixed'];
    }

    /** @dataProvider modes */
    public function testBracketedKeywordsAndPlaceholdersSurviveCompilationAndExecution(?SqlDialect $dialect, string $name): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\NAME" softDeleteColumn="deleted_at">
  <select id="limits" resultType="array">SELECT [limit] FROM budgets</select>
  <select id="filtered" resultType="array" globalFilter="[order by] = #{kind}">
    SELECT [limit], [where] FROM budgets <if test="sort">ORDER BY [order by]</if>
  </select>
  <select id="named" resultType="array">
    SELECT [#{id}] AS v FROM budgets WHERE id = #{id}
  </select>
  <select id="substitute" resultType="array" textSubstitution="identifier">
    SELECT [${column}] AS v, ${column} AS x FROM budgets
  </select>
  <select id="property" resultType="array">
    SELECT [:source.id] AS v FROM budgets WHERE id = #{source.id}
  </select>
  <select id="spaces" resultType="array">SELECT [two  words] AS v FROM budgets</select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml(str_replace('NAME', $name, $xml), dialect: $dialect);
        $client = new PdoClient(new SqliteAccess([]));
        $client->update(<<<'SQL'
CREATE TABLE budgets (id INTEGER, [order by] INTEGER, [limit] INTEGER, [where] TEXT,
    [#{id}] TEXT, [${column}] TEXT, [:source.id] TEXT, [two  words] TEXT, deleted_at TEXT)
SQL);
        $client->insert("INSERT INTO budgets VALUES (1, 5, 42, 'a', 'b', 'c', 'd', 'e', NULL), (2, 5, 99, 'z', 'z', 'z', 'z', 'z', 'deleted')");
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);

        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $path) {
            require_once $path;
        }
        $class = $mapping->symbols->dataAccess;
        $access = new $class($registry);
        self::assertSame([['limit' => 42]], $access->limits());
        self::assertSame([['limit' => 42, 'where' => 'a']], $access->filtered(kind: 5, sort: true));
        self::assertSame([], $access->filtered(kind: 0, sort: false));
        self::assertSame([['v' => 'b']], $access->named(1));
        self::assertSame([['v' => 'c', 'x' => 1]], $access->substitute('id'));
        self::assertSame([['v' => 'd']], $access->property((object)['id' => 1]));
        self::assertSame([['v' => 'e']], $access->spaces());
        self::assertSame([], SqlDiagnostics::validate([$mapping], $registry, strict: true)['errors']);
    }

    /** @dataProvider modes */
    public function testNestedQueryAndFieldUpdatesUseTheSelectedLexer(?SqlDialect $dialect, string $name): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\NestedNAME" interface="Test\Integration\BracketQueries">
  <select id="pick" resultType="array" textSubstitution="raw">SELECT (${query}) AS value</select>
  <select id="many" resultType="array" textSubstitution="raw">
    SELECT <foreach collection="queries" item="q" separator=",">(${q}) AS value</foreach>
  </select>
  <update id="rename">
    UPDATE [two  words] <set><if test="fields.name">[item  name] = #{name},</if></set> WHERE [item  id] = #{id}
  </update>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml(str_replace('NAME', $name, $xml), dialect: $dialect);
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE [two  words] ([item  id] INTEGER, [item  name] TEXT, [:id] TEXT)');
        $client->insert("INSERT INTO [two  words] VALUES (1, 'before', 'ok')");
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $path) {
            require_once $path;
        }
        $class = $mapping->symbols->dataAccess;
        $access = new $class($registry);
        $query = new RawExpression('SELECT [:id] FROM [two  words] WHERE [item  id] = :id', ['id' => 1]);
        self::assertSame([['value' => 'ok']], $access->pick($query));
        self::assertSame([['value' => 'ok']], $access->many([$query]));
        $access->rename(fields: ['name' => true], id: 1, name: 'after');
        self::assertSame([['v' => 'after']], $client->select('SELECT [item  name] AS v FROM [two  words]'));
    }

    public function testAutoPreservesThreeInterpretationsOfTheSameSource(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\ThreeDialects">
  <select id="read" resultType="array">SELECT [#{value}] --2 + #{extra}</select>
</mapper>
XML);
        $plan = $mapping->statement('read')->sql;
        self::assertSame(['value' => 'value'], $plan->forDialect(SqlDialect::PgSql)->bindings);
        self::assertSame(['value' => 'value', 'extra' => 'extra'], $plan->forDialect(SqlDialect::MySql)->bindings);
        self::assertSame([], $plan->forDialect(SqlDialect::Sqlite)->bindings);
        self::assertSame('SELECT [#{value}]', trim($plan->forDialect(SqlDialect::Sqlite)->sql));
    }

    public function testFixedSqliteDoesNotDeclarePhantomBindsOrTreatAColumnAsALock(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\Quoted">
  <select id="all" resultType="array" globalFilter="[${unused}] = 1">
    SELECT [FOR UPDATE], [UNION], [#{missing}], [--] FROM budgets
  </select>
  <insert id="put" upsert="pg" upsertConflict="id" returning="id">
    INSERT INTO budgets(id, [#{hidden}]) VALUES(#{id}, 1)
  </insert>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: SqlDialect::Sqlite);
        self::assertSame([], $mapping->mapper->getStatement('all')->getParamOrder());
        self::assertSame(['id'], $mapping->mapper->getStatement('put')->getParamOrder());
        $files = (new StubGenerator())->generate($mapping);
        $php = $files['Test/Generated/Quoted/QuotedDataAccess.php'];
        self::assertStringContainsString('[#{missing}]', $php);
        self::assertStringContainsString('[#{hidden}]', $php);
        self::assertStringNotContainsString('->dialect', $php);
    }

    public function testBracketCannotStraddleADynamicBranchInSqlite(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('dynamic tag boundary');
        (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Unsafe">
  <select id="all" resultType="array">SELECT [name<if test="x"> suffix</if>] FROM budgets</select>
</mapper>
XML, dialect: SqlDialect::Sqlite);
    }

    public function testPostgresSubscriptsCanStillReferenceMapperParameters(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Indices">
  <select id="item" resultType="array">SELECT (ARRAY[#{value}])[#{index}]</select>
</mapper>
XML, dialect: SqlDialect::PgSql);
        $variant = $mapping->statement('item')->sql->primary;
        self::assertSame('SELECT (ARRAY[:value])[:index]', $variant->sql);
        self::assertSame(['value' => 'value', 'index' => 'index'], $variant->bindings);
    }
}

interface BracketQueries
{
    public function pick(RawExpression $query): array;

    public function many(array $queries): array;

    public function rename(array $fields, int $id, string $name): void;
}
