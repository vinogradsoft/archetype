<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\CompiledMapping;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use Archetype\Diagnostics\StatementExplanation;
use Archetype\Mapper\SessionContext;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\SqliteAccess;

final class SqliteDialectTest extends TestCase
{
    public static function modes(): iterable
    {
        yield 'automatic' => [null, 'BracketAuto'];
        yield 'fixed' => [SqlDialect::Sqlite, 'BracketFixed'];
    }

    /** @dataProvider modes */
    public function testSqliteKeepsQuotedMarkersAndDollarInIdentifiers(?SqlDialect $dialect, string $name): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\MarkersNAME">
  <select id="pick" resultType="array">
    SELECT #{id} AS a, #{extra} + #{id} AS b, price$usd AS c, [@name] AS d, [$name] AS e
    FROM amounts /* @inComment $inComment */ -- @tail $tail
  </select>
  <select id="literal" resultType="array" textSubstitution="raw">SELECT ${expr} AS v</select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml(str_replace('NAME', $name, $xml), dialect: $dialect);
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE amounts (price$usd INT, [@name] INT, [$name] INT)');
        $db->insert('INSERT INTO amounts VALUES (3, 4, 5)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $access = new ($mapping->symbols->dataAccess)($clients);
        self::assertSame([['a' => 7, 'b' => 9, 'c' => 3, 'd' => 4, 'e' => 5]], $access->pick(id: 7, extra: 2));
        self::assertSame([['v' => '@name $name']], $access->literal("'@name \$name' /* @tail */"));
        $expression = new RawExpression('(SELECT price$usd + :n FROM amounts WHERE [@name] = 4)', ['n' => 2]);
        self::assertSame([['v' => 5]], $access->literal($expression));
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
    SELECT [#{source.id}] AS v FROM budgets WHERE id = #{source.id}
  </select>
  <select id="spaces" resultType="array">SELECT [two  words] AS v FROM budgets</select>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml(str_replace('NAME', $name, $xml), dialect: $dialect);
        $client = new PdoClient(new SqliteAccess([]));
        $client->update(<<<'SQL'
CREATE TABLE budgets (id INTEGER, [order by] INTEGER, [limit] INTEGER, [where] TEXT,
    [#{id}] TEXT, [${column}] TEXT, [#{source.id}] TEXT, [two  words] TEXT, deleted_at TEXT)
SQL);
        $client->insert("INSERT INTO budgets VALUES (1, 5, 42, 'a', 'b', 'c', 'd', 'e', NULL), (2, 5, 99, 'z', 'z', 'z', 'z', 'z', 'deleted')");
        $registry = new ClientRegistry();
        $registry->register('default', static fn() => $client);

        GeneratedClasses::load((new StubGenerator())->generate($mapping));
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

    public function testOnlySqliteTreatsADriverParameterInBracketsAsAQuotedName(): void
    {
        $xml = <<<'XML'
<mapper namespace="Test\Generated\BracketParameter">
  <select id="property" resultType="array">
    SELECT [:source.id] AS v FROM budgets WHERE id = #{source.id}
  </select>
</mapper>
XML;
        $compiler = new MappingCompiler();
        $fixed = $compiler->compileXml($xml, dialect: SqlDialect::Sqlite);
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE budgets (id INTEGER, [:source.id] TEXT)');
        $client->insert("INSERT INTO budgets VALUES (1, 'd')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        GeneratedClasses::load((new StubGenerator())->generate($fixed));
        $access = new ($fixed->symbols->dataAccess)($clients);
        self::assertSame([['v' => 'd']], $access->property((object)['id' => 1]));

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage(':source.id');
        $compiler->compileXml($xml);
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
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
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

    public static function inserts(): iterable
    {
        foreach (self::modes() as $mode => [$dialect, $name]) {
            yield "$mode insert" => [$dialect, $name . 'Insert', false];
            yield "$mode upsert" => [$dialect, $name . 'Upsert', true];
        }
    }

    /** @dataProvider inserts */
    public function testBracketedColumnSurvivesInsertPlanningAndExecution(?SqlDialect $dialect, string $name, bool $upsert): void
    {
        $directive = $upsert ? 'upsert="pg" upsertConflict="id"' : '';
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Generated\\{$name}" interface="Test\Integration\BracketInserts">
  <insert id="put" {$directive} returning="id">
    INSERT INTO tags (id, [#{note}]) VALUES (#{id}, #{note})
  </insert>
</mapper>
XML, dialect: $dialect);
        $variant = $mapping->dml('put')->sql->forDialect(SqlDialect::Sqlite);
        $expected = 'INSERT INTO tags (id, [#{note}]) VALUES (:id, :note)'
            . ($upsert ? ' ON CONFLICT (id) DO NOTHING' : '') . ' RETURNING id';
        self::assertSame($expected, $variant->sql);
        self::assertEquals(['id' => 'id', 'note' => 'note'], $variant->bindings);
        $explanation = StatementExplanation::describe($mapping, 'put')['variants']['sqlite'];
        self::assertSame($variant->sql, $explanation['sql']);
        self::assertSame($variant->bindings, array_column($explanation['bindings'], 'source', 'key'));

        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE tags (id INTEGER PRIMARY KEY, [#{note}] TEXT)');
        $calls = [];
        $client->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        $inserts = $this->repository($mapping, $client);
        self::assertSame(5, $inserts->put(5, 'ok'));
        self::assertEquals([[$expected, ['id' => 5, 'note' => 'ok']]], $calls);
        self::assertSame([['id' => 5, '#{note}' => 'ok']], $client->select('SELECT * FROM tags'));
    }

    /** @dataProvider modes */
    public function testUpsertKeepsPolicyBindingsAndQuotedSpacesOnConflict(?SqlDialect $dialect, string $name): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\Generated\\{$name}Policy" interface="Test\Integration\ScopedInserts"
        tenantColumn="org_id" tenantParam="org" auditCreatedByColumn="created_by" auditActorParam="actor">
  <insert id="put" upsert="pg" upsertConflict="org_id,id" upsertUpdate="note" returning="id">
    INSERT INTO [two  words] (id, note) VALUES (#{id}, #{note}); --end #{hidden}
  </insert>
</mapper>
XML, dialect: $dialect);
        $variant = $mapping->dml('put')->sql->forDialect(SqlDialect::Sqlite);
        self::assertSame(
            'INSERT INTO [two  words] (id, note, created_by, org_id) VALUES (:id, :note, :actor, :org)'
            . ' ON CONFLICT (org_id, id) DO UPDATE SET note = EXCLUDED.note RETURNING id',
            $variant->sql,
        );
        self::assertEquals(['id' => 'id', 'note' => 'note', 'org' => 'org', 'actor' => 'actor'], $variant->bindings);
        $client = new PdoClient(new SqliteAccess([]));
        $client->update('CREATE TABLE [two  words] (id INTEGER, note TEXT, created_by INTEGER, org_id INTEGER, PRIMARY KEY (org_id, id))');
        $inserts = $this->repository($mapping, $client);
        self::assertSame(5, $inserts->put(5, 'first', 1, 7));
        self::assertSame(5, $inserts->put(5, 'other', 2, 8));
        self::assertSame(5, $inserts->put(5, 'updated', 1, 9));
        self::assertSame([
            ['id' => 5, 'note' => 'updated', 'created_by' => 7, 'org_id' => 1],
            ['id' => 5, 'note' => 'other', 'created_by' => 8, 'org_id' => 2],
        ], $client->select('SELECT * FROM [two  words] ORDER BY org_id'));
    }

    private function repository(CompiledMapping $mapping, PdoClient $client): object
    {
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $registry = $mapping->symbols->registry;
        $repository = $mapping->symbols->repository;
        return new $repository($registry::create($clients, new SessionContext()));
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
        $files = (new StubGenerator())->generate($mapping)->all();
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

interface BracketInserts
{
    public function put(int $id, string $note): int;
}

interface ScopedInserts
{
    public function put(int $id, string $note, int $org, int $actor): int;
}
