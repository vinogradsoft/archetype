<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Query\BindableQuery;
use Archetype\Query\Query;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\SqliteAccess;

final class CodegenTextSubstitutionIntegrationTest extends TestCase
{
    /** @group security */
    public function testJoinedIdentifierTextIsValidatedAsOneName(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\JoinedNames" textSubstitution="identifier">
              <select id="alias" resultType="array">SELECT 1 AS ${left}${right}</select>
              <select id="suffix" resultType="array">SELECT 1 AS ${left}${right}<if test="apply">name</if></select>
              <select id="optional" resultType="array">SELECT 1 AS ${left}<if test="apply">${right}</if></select>
              <select id="listAlias" resultType="array">SELECT 1 AS <foreach collection="pieces">${item}</foreach></select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $queries = [];
        $db->setLogger(static function ($kind, $sql) use (&$queries): void { $queries[] = $sql; });
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $access = new ($mapping->symbols->dataAccess)($clients);
        self::assertSame([['readable' => 1]], $access->alias(left: 'read', right: 'able'));
        self::assertSame([['username' => 1]], $access->listAlias(['us', 'er', 'name']));
        self::assertSame([['username' => 1]], $access->suffix(left: 'us', right: 'er', apply: true));
        foreach ([
            fn() => $access->alias(left: 'O', right: 'R'),
            fn() => $access->alias(left: 'Ov', right: 'eR'),
            fn() => $access->listAlias(['wi', 'ND', 'ow']),
            fn() => $access->alias(left: 'N', right: 'ULL'),
            fn() => $access->suffix(left: 'us', right: 'er', apply: false),
            fn() => $access->alias(left: 'curr', right: 'ent_role'),
            fn() => $access->optional(left: 'A', apply: true, right: 'ND'),
            fn() => $access->listAlias(['U', 'NI', 'ON']),
        ] as $call) {
            try {
                $call();
                self::fail('Accepted a keyword assembled from identifier text');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Invalid identifier', $error->getMessage());
            }
        }
        self::assertSame(['SELECT 1 AS readable', 'SELECT 1 AS username', 'SELECT 1 AS username'], $queries);
    }

    /** @group security */
    public function testUnknownClientDialectProtectsParameterSuffixes(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\PortableSubstitution" textSubstitution="raw">
              <select id="value" resultType="array">SELECT #{id}${tail} AS v</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = $this->createMock(Client::class);
        $db->expects(self::once())->method('select')->with('SELECT :id + 1 AS v', ['id' => 4])->willReturn([['v' => 5]]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $access = new ($mapping->symbols->dataAccess)($clients);
        self::assertSame([['v' => 5]], $access->value(id: 4, tail: ' + 1'));
        foreach (['::int', '(arg)', '(1)'] as $suffix) {
            try {
                $access->value(id: 4, tail: $suffix);
                self::fail('Accepted a dialect-dependent suffix');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
            }
        }
    }

    /**
     * @group security
     * @dataProvider targets
     */
    public function testIdentifierExpressionsAreRejectedBeforeExecutingSql(?SqlDialect $dialect): void
    {
        $namespace = 'Test\Generated\NamedColumn' . ($dialect?->value ?? 'Auto');
        $mapping = (new MappingCompiler())->compileXml(str_replace('Test\Names', $namespace, <<<'XML'
<mapper namespace="Test\Names" textSubstitution="identifier">
  <select id="byName" resultType="array">
    SELECT name FROM users WHERE id = #{id} ORDER BY ${sort}
  </select>
</mapper>
XML), dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $db->insert("INSERT INTO users VALUES (1, 'Ada')");
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $access = new ($mapping->symbols->dataAccess)($clients);
        $log = [];
        $db->setLogger(static function ($type, $sql, $bind) use (&$log): void {
            $log[] = [$sql, $bind];
        });
        self::assertSame([['name' => 'Ada']], $access->byName(id: 1, sort: 'users.name DESC, id'));
        self::assertSame([['SELECT name FROM users WHERE id = :id ORDER BY users.name DESC, id', ['id' => 1]]], $log);
        foreach (['length(name)', ['name', 'lower(name)'], 'CASE', 'name DESC, id AS k', 'USER', 'CURRENT_ROLE', 'oVER', ['id', 'users.window ASC'], []] as $sort) {
            try {
                $access->byName(id: 1, sort: $sort);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Invalid identifier list', $error->getMessage());
                self::assertCount(1, $log);
                continue;
            }
            self::fail('Expected invalid identifier');
        }
    }

    /** @dataProvider targets */
    public function testSqliteUpdatesBindBothOccurrencesOrLeaveTheRowAlone(?SqlDialect $dialect): void
    {
        $namespace = 'Test\Generated\SqliteWrite' . ($dialect?->value ?? 'Auto');
        $mapping = (new MappingCompiler())->compileXml(str_replace('Test\Write', $namespace, <<<'XML'
<mapper namespace="Test\Write" textSubstitution="raw">
  <update id="save">
    UPDATE sample SET original = #{v}, converted = CAST(#{v} AS INTEGER) WHERE id = #{key}
  </update>
  <update id="convert">
    UPDATE sample SET original = #{v}, converted = #{v}${op} WHERE id = #{key}
  </update>
  <update id="expression">
    UPDATE sample SET original = #{v}, converted = ${expr} WHERE id = #{key}
  </update>
  <update id="split">
    UPDATE sample SET original = #{v}, converted = #{v}:${op}int WHERE id = #{key}
  </update>
</mapper>
XML), dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $db->update('CREATE TABLE sample (id INTEGER PRIMARY KEY, original INTEGER, converted INTEGER)');
        $db->insert('INSERT INTO sample VALUES (1, 11, 11)');
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $access = new ($mapping->symbols->dataAccess)($clients);
        $writes = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$writes): void {
            if ($kind === 'update') {
                $writes[] = [$sql, $bind];
            }
        });
        $read = static fn() => $db->select('SELECT original, converted FROM sample WHERE id = 1')[0];
        self::assertSame(1, $access->save(v: 7, key: 1)['rowCount']);
        self::assertSame([[
            'UPDATE sample SET original = :v, converted = CAST(:v AS INTEGER) WHERE id = :key',
            ['v' => 7, 'key' => 1],
        ]], $writes);
        self::assertSame(['original' => 7, 'converted' => 7], $read());
        foreach ([
            fn() => $access->convert(v: 9, op: '::int', key: 1),
            fn() => $access->convert(v: 9, op: '(arg)', key: 1),
            fn() => $access->split(v: 9, op: ':', key: 1),
            fn() => $access->expression(v: 9, expr: '?', key: 1),
            fn() => $access->expression(v: 9, expr: '?2', key: 1),
            fn() => $access->expression(v: 9, expr: new RawExpression(':a + :a::int', ['a' => 5]), key: 1),
            fn() => $access->expression(v: 9, expr: new RawExpression(':a + :a(arg)', ['a' => 5]), key: 1),
            fn() => $access->expression(v: 9, expr: new RawExpression('?2'), key: 1),
            fn() => $access->expression(v: 9, expr: new RawExpression(':missing'), key: 1),
            fn() => $access->expression(v: 9, expr: new RawExpression(':v'), key: 1),
        ] as $call) {
            try {
                $call();
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                self::assertCount(1, $writes);
                self::assertSame(['original' => 7, 'converted' => 7], $read());
                continue;
            }
            self::fail('An unbound parameter reached SQLite');
        }
    }

    /** @dataProvider targets */
    public function testOnlySeparatedParametersReachTheDriver(?SqlDialect $dialect): void
    {
        $namespace = 'Test\Generated\ParameterEdges' . ($dialect?->value ?? 'Auto');
        $mapping = (new MappingCompiler())->compileXml(str_replace('Test\Edges', $namespace, <<<'XML'
<mapper namespace="Test\Edges" textSubstitution="raw">
  <select id="direct" resultType="array">
    SELECT #{id} AS a, #{id}${op} AS b, #{id2} AS c
  </select>
  <select id="branch" resultType="array">
    SELECT #{id} AS a, #{id}<if test="apply">${op}</if> AS b
  </select>
  <select id="loop" resultType="array">
    <foreach collection="ids" separator=" UNION ALL ">
      SELECT #{item} AS a, #{item}${op} AS b
    </foreach>
  </select>
  <select id="nested" resultType="array">
    SELECT ${query}${op} AS a
  </select>
  <select id="prefix" resultType="array">
    SELECT #{id} AS a, ${op}#{id} AS b
  </select>
  <select id="pieces" resultType="array">
    SELECT <foreach collection="parts" empty="null">${item}</foreach> AS a
  </select>
  <select id="suffix" resultType="array">
    SELECT ${query}(arg) AS a
  </select>
  <select id="trimmed" resultType="array">
    SELECT <trim suffixOverrides=",">#{id}${op},</trim>AS a
  </select>
</mapper>
XML), dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $db = new PdoClient(new SqliteAccess([]));
        $log = [];
        $db->setLogger(static function ($type, $sql, $bind) use (&$log): void {
            $log[] = [$sql, $bind];
        });
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $db);
        $queries = ($mapping->symbols->registry)::create($clients, new SessionContext());
        $query = new RawExpression(':id', ['id' => 7]);
        self::assertSame([['a' => 7, 'b' => 8, 'c' => 9]], $queries->direct(id: 7, op: '+1', id2: 9));
        self::assertSame(['SELECT :id AS a, :id+1 AS b, :id2 AS c', ['id' => 7, 'id2' => 9]], $log[0]);
        self::assertSame([['a' => null, 'b' => null]], $queries->branch(id: null, apply: false, op: 'suffix'));
        self::assertSame([['a' => 7, 'b' => 8]], $queries->branch(id: 7, apply: true, op: ' + 1'));
        self::assertSame([['a' => 7, 'b' => 8], ['a' => 8, 'b' => 9]], $queries->loop(ids: [7, 8], op: '+1'));
        self::assertSame([['a' => 8]], $queries->nested(query: $query, op: '+1'));
        self::assertSame([['a' => 7, 'b' => -7]], $queries->prefix(id: 7, op: '-'));
        self::assertSame([['a' => 8]], $queries->pieces([$query, '', '+1']));
        self::assertSame([['a' => null]], $queries->pieces(['', '']));
        self::assertSame([['a' => 8]], $queries->trimmed(id: 7, op: '+(1)'));
        self::assertSame([['a' => ':extra']], $queries->nested(query: "':extra'", op: ' /* :id */'));
        self::assertCount(10, $log);

        foreach ([
            fn() => $queries->direct(id: 7, op: 'suffix', id2: 9),
            fn() => $queries->direct(id: 7, op: '2', id2: 9),
            fn() => $queries->direct(id: 7, op: 'Я', id2: 9),
            fn() => $queries->direct(id: 7, op: '${value}', id2: 9),
            fn() => $queries->branch(id: 7, apply: true, op: '$tmp'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + :extra'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + :1'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + :имя'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + @extra'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + $extra'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + #extra'),
            fn() => $queries->branch(id: 7, apply: true, op: ' + :$'),
            fn() => $queries->nested(query: new RawExpression('SELECT @extra'), op: ''),
            fn() => $queries->nested(query: new RawExpression('SELECT :$'), op: ''),
            fn() => $queries->loop(ids: [7, 8], op: 'suffix'),
            fn() => $queries->loop(ids: [7, 8], op: '::int'),
            fn() => $queries->suffix(query: $query),
            fn() => $queries->branch(id: 7, apply: true, op: '(arg)'),
            fn() => $queries->pieces([$query, ':', '', ':int']),
            fn() => $queries->nested(query: $query, op: 'suffix'),
            fn() => $queries->prefix(id: 7, op: ':'),
            fn() => $queries->pieces([$query, '', 'suffix']),
            fn() => $queries->pieces([':', 'extra']),
            fn() => $queries->pieces(['@', '', 'extra']),
            fn() => $queries->pieces(['$', 'extra']),
            fn() => $queries->pieces(['#', 'extra']),
            fn() => $queries->pieces(['$', '::', 'extra']),
            fn() => $queries->pieces(['@:', ':', 'extra']),
            fn() => $queries->trimmed(id: 7, op: ''),
        ] as $call) {
            try {
                $call();
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
                self::assertCount(10, $log);
                continue;
            }
            self::fail('A substitution changed the parameter name');
        }
    }

    public static function targets(): iterable
    {
        yield 'automatic' => [null];
        yield 'fixed' => [SqlDialect::Sqlite];
    }

    public function testOnlyActiveOccurrencesAreInterpolatedAndRepeatedQueriesShareTheirValues(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\RepeatedQuery" textSubstitution="raw">
  <select id="twice" resultType="array">
    SELECT '${q}' AS literal, ${q} AS a, ${q} AS b /* ${q} */
  </select>
</mapper>
XML);
        $files = (new StubGenerator())->generate($mapping);
        GeneratedClasses::load($files);
        $db = new PdoClient(new SqliteAccess([]));
        $log = [];
        $db->setLogger(static function ($type, $sql, $bind) use (&$log): void {
            $log[] = [$sql, $bind];
        });
        $clients = new ClientRegistry();
        $clients->register('default', fn() => $db);
        $queries = ($mapping->symbols->registry)::create($clients, new SessionContext());
        self::assertSame([['literal' => '${q}', 'a' => 7, 'b' => 7]], $queries->twice(Query::raw('?', [7])));
        self::assertSame([[
            "SELECT '\${q}' AS literal, :__text_0_0___qbr0 AS a, :__text_0_0___qbr0 AS b /* \${q} */",
            ['__text_0_0___qbr0' => 7],
        ]], $log);
    }

    public function testNestedQueriesHaveIndependentBindings(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\NestedQueries" textSubstitution="raw">
  <select id="fixed" resultType="array">
    SELECT CAST((${left}) AS INT) AS a, CAST((${right}) AS INT) AS b, CAST(#{__qb0} AS INT) AS c
  </select>
  <select id="dynamic" resultType="array">
    SELECT <if test="include"> CAST((${first}) AS INT) AS a, </if>
    <foreach collection="queries" item="q" index="qIndex" separator=",">CAST((${q}) AS INT) AS value_${qIndex}</foreach>
  </select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $queries = \Test\Generated\NestedQueries\NestedQueriesRegistry::create($clients, new SessionContext());
        $first = new RawExpression('SELECT :__qb0', ['__qb0' => 1]);
        $second = new RawExpression('SELECT :__qb0', ['__qb0' => 2]);
        self::assertSame([['a' => 1, 'b' => 2, 'c' => 3]], $queries->fixed(left: $first, right: $second, __qb0: 3));
        $nested = [Query::raw('SELECT ?', [4]), Query::raw('SELECT ?', [5])];
        self::assertSame([['a' => 1, 'value_0' => 4, 'value_1' => 5]],
            $queries->dynamic(include: true, first: $first, queries: $nested));
        self::assertSame([['value_0' => 4, 'value_1' => 5]],
            $queries->dynamic(include: false, first: $first, queries: $nested));
    }

    public function testTypedSubqueryIsAcceptedInTextPosition(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Generated\Subquery" interface="Test\Integration\SubqueryMethods" textSubstitution="raw">
  <select id="one" resultType="array">SELECT CAST((${query}) AS INT) AS answer</select>
</mapper>
XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', fn() => new PdoClient(new SqliteAccess([])));
        $queries = \Test\Generated\Subquery\SubqueryRegistry::create($clients, new SessionContext());
        self::assertSame([['answer' => 42]], $queries->one(Query::raw('SELECT ?', [42])));
    }

    public function testSeparatedIdentifierUsesCompiledConcatenation(): void
    {
        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = ProjectRoot::path('tests/fixtures/xml/codegen/codegen-user-textsub.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $files = $generator->generate($mapping)->all();

        $dataAccessPath = 'Archetype/Codegen/User/ExampleTextSub/ExampleTextSubDataAccess.php';
        $this->assertArrayHasKey($dataAccessPath, $files);

        $code = $files[$dataAccessPath];

        $this->assertStringContainsString(
            "\\Archetype\\Query\\QueryInterpolation::formatTextParams(['orderBy' => \$orderBy], 'identifier', \$bind)",
            $code
        );
        self::assertStringContainsString("'SELECT id, username FROM users ORDER BY ' . \$__text['orderBy']", $code);
        self::assertStringNotContainsString('SqlFragments::join', $code);
    }
}

interface SubqueryMethods
{
    public function one(BindableQuery $query): array;
}
