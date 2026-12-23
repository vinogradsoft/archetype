<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Database\ClientRegistry;
use Archetype\Database\MySqlPdoAccess;
use Archetype\Database\PdoClient;
use Archetype\Database\PgSqlPdoAccess;
use Archetype\Diagnostics\SchemaDiagnostics;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Query\Query;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ServerDatabase;
use Test\Support\SqliteAccess;

final class DbE2eSqlCompositionTest extends TestCase
{
    public static function engines(): iterable
    {
        foreach (['PG', 'MYSQL', 'SQLITE'] as $driver) {
            yield "{$driver} auto" => [$driver, false];
            yield "{$driver} fixed" => [$driver, true];
        }
    }

    /** @dataProvider engines */
    public function testPolicyAndNestedQuerySupplyIndependentRepeatedBindings(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $db->update('CREATE TEMPORARY TABLE samples (id INT PRIMARY KEY, tenant_id INT)');
        $db->update('CREATE TEMPORARY TABLE candidates (id INT PRIMARY KEY)');
        $db->insert('INSERT INTO samples VALUES (1, 2), (2, 1)');
        $db->insert('INSERT INTO candidates VALUES (1), (2)');
        $name = 'PolicyBindings' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $access = $this->access($db, $fixed ? $db->providerCapabilities()->dialect : null, <<<XML
<mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="owner">
  <select id="read" policyScopeParam="scope" textSubstitution="raw" resultType="array">
    SELECT id FROM samples WHERE id IN (\${ids}) ORDER BY id
  </select>
</mapper>
XML);
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $scope = $this->createStub(PolicyScopeProvider::class);
        $scope->method('providePolicyScope')->willReturn(new SqlPolicyScope('id = :allow_id OR id = :allow_id', [':allow_id' => 2]));
        $ids = new RawExpression('SELECT id FROM candidates WHERE id = :owner OR id = :owner', [':owner' => 2]);
        $sql = 'SELECT id FROM samples WHERE id IN (SELECT id FROM candidates WHERE id = :__text_0_0_owner OR id = :__text_0_0_owner)'
            . ' AND tenant_id = :owner AND (id = :allow_id OR id = :allow_id) ORDER BY id';
        foreach ([1 => [2], 2 => []] as $owner => $expected) {
            $rows = $access->read(owner: $owner, scope: $scope, ids: $ids);
            self::assertSame($expected, array_map('intval', array_column($rows, 'id')));
            self::assertSame([$sql, ['owner' => $owner, '__text_0_0_owner' => 2, 'allow_id' => 2]], end($calls));
        }
        foreach (['owner', ':owner', '::owner', ':__text_0_0_owner'] as $key) {
            $invalid = $this->createStub(PolicyScopeProvider::class);
            $invalid->method('providePolicyScope')->willReturnCallback(
                static fn() => new SqlPolicyScope('id > 0', [$key => 2]),
            );
            try {
                $access->read(owner: 1, scope: $invalid, ids: $ids);
            } catch (\InvalidArgumentException|\RuntimeException $error) {
                self::assertStringContainsString('Policy scope binding key', $error->getMessage());
                self::assertCount(2, $calls);
                continue;
            }
            self::fail('A policy replaced an active binding');
        }
    }

    /** @dataProvider engines */
    public function testFixedAndOptionalFiltersShareTheSameBindings(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $db->update('CREATE TEMPORARY TABLE samples (id INT, tenant_id INT, deleted_at INT)');
        $db->insert('INSERT INTO samples VALUES (1, 1, NULL), (2, 1, 3), (3, 1, NULL), (1, 2, NULL)');
        $name = 'CombinedFilters' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $access = $this->access($db, $fixed ? $db->providerCapabilities()->dialect : null, <<<XML
<mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="owner"
        globalFilter="id = #{range.id} OR id = 2" softDeleteColumn="deleted_at">
  <select id="read" withDeletedParam="allRows" policyScopeParam="scope" resultType="array">
    SELECT id FROM samples WHERE id >= #{range__id} ORDER BY id
  </select>
</mapper>
XML);
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $scope = $this->createStub(PolicyScopeProvider::class);
        $scope->method('providePolicyScope')->willReturn(new SqlPolicyScope('id >= :start', [':start' => 1]));
        $head = 'SELECT id FROM samples WHERE id >= :range__id AND tenant_id = :owner AND (id = :range__id_1 OR id = 2)';
        foreach ([[false, 1, [1]], [true, 1, [1, 2]], [true, 3, [2, 3]]] as [$all, $id, $expected]) {
            $rows = $access->read(owner: 1, range__id: 1, range: (object)['id' => $id], allRows: $all, scope: $scope);
            self::assertSame($expected, array_map('intval', array_column($rows, 'id')));
            self::assertSame([
                $head . ($all ? '' : ' AND deleted_at IS NULL') . ' AND id >= :start ORDER BY id',
                ['range__id' => 1, 'range__id_1' => $id, 'owner' => 1, 'start' => 1],
            ], end($calls));
        }
        self::assertCount(3, $calls);
    }

    /** @dataProvider engines */
    public function testDynamicPolicyUsesTheKnownDialectForCommentBoundaries(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $db->update('CREATE TEMPORARY TABLE samples (id INT, tenant_id INT)');
        $db->insert('INSERT INTO samples VALUES (1, 1), (2, 2)');
        $name = 'DynamicComments' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $access = $this->access($db, $fixed ? $db->providerCapabilities()->dialect : null, <<<XML
<mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="owner">
  <select id="read" resultType="array">
    SELECT id FROM samples WHERE id = #{id}
    <if test="includeNote"> /*! OR id = 2 */</if>
    ORDER BY id
  </select>
</mapper>
XML);
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $values = ['id' => 1, 'owner' => 2];
        $head = 'SELECT id FROM samples WHERE id = :id';
        $tail = ' AND tenant_id = :owner ORDER BY id';
        self::assertSame([], $access->read(id: 1, owner: 2, includeNote: false));
        self::assertSame([[$head . $tail, $values]], $calls);
        if ($driver === 'MYSQL') {
            try {
                $access->read(id: 1, owner: 2, includeNote: true);
                self::fail('Expected an ambiguous comment to stop composition');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('ambiguous', $error->getMessage());
                self::assertCount(1, $calls);
            }
            return;
        }
        self::assertSame([], $access->read(id: 1, owner: 2, includeNote: true));
        self::assertSame([$head . ' /*! OR id = 2 */' . $tail, $values], $calls[1]);
        self::assertCount(2, $calls);
    }

    /** @dataProvider engines */
    public function testBuilderPredicatesMatchExplicitGroups(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $db->update('CREATE TEMPORARY TABLE samples (id INT, tenant_id INT)');
        $db->insert('INSERT INTO samples VALUES (1, 2), (2, 1), (2, 1), (3, 1)');
        $mode = $fixed ? $db->providerCapabilities()->dialect : null;
        $comment = !$fixed ? '-- ' : ($driver === 'MYSQL' ? '#' : '--');
        $predicate = "id = ? {$comment}don't bind ?\n OR id = ?";
        $reference = $db->select('SELECT id FROM samples WHERE (id = 1 OR id = 2) AND tenant_id = 1 ORDER BY id');
        $groups = $db->select('SELECT id, COUNT(*) AS n FROM samples GROUP BY id, tenant_id'
            . ' HAVING (id = 1 OR id = 2) AND tenant_id = 1 ORDER BY id');
        self::assertCount(2, $reference);
        self::assertSame([2], array_map('intval', array_column($groups, 'n')));
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $select = Query::select('id', $mode)->from('samples')
            ->where($predicate, [1, 2])->where("tenant_id = ? /* ? */ AND '?' = '?'", [1])->orderBy('id');
        $group = Query::select('id, COUNT(*) AS n', $mode)->from('samples')->groupBy('id, tenant_id')
            ->having($predicate, [1, 2])->having('tenant_id = ? -- tail', [1])->orderBy('id');
        $nested = Query::select('id', $mode)->from('(SELECT 2 AS id) candidate')
            ->where('id IN (?)', [$select])->where('id > ?', [0]);
        self::assertSame($reference, $select->fetchAll($db));
        self::assertSame($groups, $group->fetchAll($db));
        self::assertSame([2], array_map('intval', array_column($nested->fetchAll($db), 'id')));
        $bind = ['__qb0' => 1, '__qb1' => 2, '__qb2' => 1];
        self::assertSame([
            [(string)$select, $bind], [(string)$group, $bind],
            [(string)$nested, ['__qbs0___qb0' => 1, '__qbs0___qb1' => 2, '__qbs0___qb2' => 1, '__qb0' => 0]],
        ], $calls);
    }

    /** @dataProvider engines */
    public function testNullCheckKeepsZeroIdInUpdate(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $db->update('CREATE TEMPORARY TABLE samples (id INT PRIMARY KEY, label VARCHAR(20))');
        $db->insert("INSERT INTO samples VALUES (0, 'zero'), (1, 'one'), (2, 'two')");
        $name = 'UpdateById' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $access = $this->access($db, $fixed ? $db->providerCapabilities()->dialect : null, <<<XML
<mapper namespace="Test\\Generated\\{$name}">
  <update id="rename">
    UPDATE samples SET label = #{label}
    <where><if test="id != null">id = #{id}</if></where>
  </update>
</mapper>
XML);
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        $result = $access->rename(id: 0, label: 'changed');
        self::assertSame([['UPDATE samples SET label = :label WHERE id = :id', ['label' => 'changed', 'id' => 0]]], $calls);
        self::assertSame(1, $result['rowCount']);
        self::assertSame(['changed', 'one', 'two'], array_column($db->select('SELECT label FROM samples ORDER BY id'), 'label'));
    }

    /** @dataProvider engines */
    public function testPolicyMatchesHandwrittenSql(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $dialect = $db->providerCapabilities()->dialect;
        $name = 'Samples' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $column = $driver === 'MYSQL' ? '`offset`' : '"offset"';
        $label = $dialect === SqlDialect::MariaDb ? $column : 'offset';
        $db->update("CREATE TEMPORARY TABLE samples ({$column} INT, tenant_id INT, actor INT, v INT)");
        $db->update('CREATE TEMPORARY TABLE expected AS SELECT * FROM samples');
        $access = $this->access($db, $fixed ? $dialect : null, <<<XML
<mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="tenant"
        auditUpdatedByColumn="actor" auditActorParam="actor">
  <insert id="add">INSERT INTO samples ({$column}, v) VALUES (8, 0), (9, 0)</insert>
  <update id="change">UPDATE samples SET v = samples.offset + #{p} WHERE samples.offset = 8 OR samples.offset = 11</update>
  <select id="read" resultType="array">SELECT s.offset FROM samples s</select>
  <select id="label" resultType="array">SELECT s. /* label */ {$label} FROM samples s</select>
  <select id="page" resultType="array">SELECT s.offset FROM samples s ORDER BY s.offset LIMIT 1 OFFSET 0</select>
  <select id="either" resultType="array">SELECT s.offset FROM samples s WHERE s.offset = 8 OR s.offset = 11 ORDER BY s.offset</select>
  <select id="find" resultType="array">SELECT s.offset FROM samples s
    <if test="threshold != null">WHERE s.offset &gt; #{threshold}</if>
  </select>
  <select id="dash" applyTenantScope="false" resultType="array">SELECT 5 --2 + #{p}</select>
  <select id="repeated" resultType="array">SELECT s.offset FROM samples s WHERE v = #{p} OR v = #{p}</select>
</mapper>
XML);
        foreach (['samples', 'expected'] as $table) {
            $db->insert("INSERT INTO {$table} VALUES (11, 3, 4, 0)");
        }
        $added = $db->insert("INSERT INTO expected ({$column}, v, actor, tenant_id) VALUES (8, 0, 5, 2), (9, 0, 5, 2)");
        self::assertSame($added['rowCount'], $access->add(tenant: 2, actor: 5)['rowCount']);
        $changed = $db->update('UPDATE expected SET v = expected.offset + 1, actor = 7'
            . ' WHERE (expected.offset = 8 OR expected.offset = 11) AND tenant_id = 2');
        self::assertSame($changed, $access->change(tenant: 2, p: 1, actor: 7));
        self::assertSame($db->select("SELECT * FROM expected ORDER BY {$column}"), $db->select("SELECT * FROM samples ORDER BY {$column}"));
        $db->delete('DELETE FROM samples WHERE samples.offset = 9');

        $read = 'SELECT s.offset FROM samples s WHERE tenant_id = :tenant';
        foreach ([2, 3, 4] as $tenant) {
            $params = ['tenant' => $tenant];
            $reference = $db->select($read, $params);
            self::assertSame($reference, $access->read($tenant));
            self::assertSame($reference, $access->label($tenant));
            self::assertSame($db->select($read . ' ORDER BY s.offset LIMIT 1 OFFSET 0', $params), $access->page($tenant));
            self::assertSame($db->select('SELECT s.offset FROM samples s WHERE (s.offset = 8 OR s.offset = 11)'
                . ' AND tenant_id = :tenant ORDER BY s.offset', $params), $access->either($tenant));
        }
        foreach ([[2, null], [2, 5], [2, 9], [3, null]] as [$tenant, $threshold]) {
            $reference = $threshold === null ? $db->select($read, ['tenant' => $tenant])
                : $db->select('SELECT s.offset FROM samples s WHERE s.offset > :threshold AND tenant_id = :tenant',
                    compact('tenant', 'threshold'));
            self::assertSame($reference, $access->find(tenant: $tenant, threshold: $threshold));
        }
        self::assertSame($db->select($read, ['tenant' => 2]), $access->repeated(tenant: 2, p: 9));
        self::assertSame($driver === 'MYSQL' ? 14 : 5, (int)array_values($access->dash(7)[0])[0]);
    }

    /** @dataProvider engines */
    public function testReturningAfterBindingTheInsertPolicy(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $dialect = $db->providerCapabilities()->dialect;
        $db->update('CREATE TEMPORARY TABLE notes (id INT PRIMARY KEY, tenant_id INT NOT NULL, title VARCHAR(20))');
        $name = 'ReturnNotes' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $xml = <<<XML
<mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="tenant">
  <insert id="plain" returning="id">INSERT INTO notes (id) VALUES (#{id});</insert>
  <insert id="optional" returning="id">
    INSERT INTO notes (id<if test="title != null">, title</if>)
    VALUES (#{id}<if test="title != null">, #{title}</if>);
  </insert>
  <insert id="column" returning="id" textSubstitution="identifier">
    INSERT INTO notes (\${field}) VALUES (#{id});
  </insert>
</mapper>
XML;
        if ($dialect === SqlDialect::MySql && $fixed) {
            $this->expectException(MappingException::class);
            $this->expectExceptionMessage('does not support RETURNING');
        }
        $access = $this->access($db, $fixed ? $dialect : null, $xml);
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        if ($dialect === SqlDialect::MySql) {
            try {
                $access->column(id: 1, field: 'id', tenant: 7);
                self::fail('Expected a provider capability error');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString("feature 'returning'", $error->getMessage());
            }
            self::assertSame([], $calls);
            return;
        }
        $results = [
            $access->plain(id: 1, tenant: 7),
            $access->optional(id: 2, title: 'new', tenant: 8),
            $access->optional(id: 3, title: null, tenant: 9),
            $access->column(id: 4, field: 'id', tenant: 10),
        ];
        self::assertCount(4, $calls);
        foreach ($results as $i => $result) {
            self::assertSame($i + 1, (int)$result['rows'][0]['id']);
            self::assertSame(1, substr_count($calls[$i][0], 'RETURNING id'));
            self::assertSame(7 + $i, $calls[$i][1]['tenant']);
        }
        $rows = $db->select('SELECT tenant_id, title FROM notes ORDER BY id');
        self::assertSame([7, 8, 9, 10], array_map('intval', array_column($rows, 'tenant_id')));
        self::assertSame([null, 'new', null, null], array_column($rows, 'title'));
    }

    public function testSchemaCheckSeesTheColumnAddedByTheSelectedInsertPlan(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE notes (id INT PRIMARY KEY)');
        $schema = $db->select('SELECT nspname FROM pg_namespace WHERE oid = pg_my_temp_schema()')[0]['nspname'];
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $mapping = (new MappingCompiler())->compileXml(<<<XML
<mapper namespace="Test\\Schema" tenantColumn="tenant_id" tenantParam="tenant">
  <insert id="add" returning="id">INSERT INTO {$schema}.notes (id) VALUES (#{id})</insert>
</mapper>
XML, dialect: SqlDialect::PgSql);
        $report = SchemaDiagnostics::validate([$mapping], $clients, strict: true);
        self::assertSame(["[Test\\Schema] insert add: unknown column 'tenant_id' in {$schema}.notes"], $report['errors']);
        $db->update('ALTER TABLE notes ADD COLUMN tenant_id INT');
        self::assertSame(['errors' => [], 'warnings' => []], SchemaDiagnostics::validate([$mapping], $clients, strict: true));
        self::assertSame([], $db->select('SELECT * FROM notes'));
    }

    public function testPostgresSliceKeepsTheTenantFilterAndDollarQuotedText(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE samples (id INT, tenant_id INT)');
        $db->insert('INSERT INTO samples VALUES (7, 2), (7, 3)');
        $access = $this->access($db, SqlDialect::PgSql, <<<'XML'
<mapper namespace="Test\Generated\PgSlice" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" resultType="array">
    SELECT (ARRAY[1,2,3])[1:array_length(ARRAY[7],1)] AS a, $tag$@x $y$tag$ AS label FROM samples WHERE id = #{id}
  </select>
</mapper>
XML);
        $calls = [];
        $db->setLogger(static function (string $kind, string $sql, ?array $bindings) use (&$calls): void {
            $calls[] = [$sql, $bindings];
        });
        self::assertSame([['a' => '{1}', 'label' => '@x $y']], $access->read(id: 7, tenant: 2));
        self::assertSame([], $access->read(id: 7, tenant: 4));
        self::assertCount(2, $calls);
        self::assertStringEndsWith('FROM samples WHERE id = :id AND tenant_id = :tenant', $calls[0][0]);
        self::assertSame(['id' => 7, 'tenant' => 2], $calls[0][1]);
        self::assertSame(['id' => 7, 'tenant' => 4], $calls[1][1]);
    }

    public function testPostgresCastsAndEscapedJsonOperatorsKeepTheirBindings(): void
    {
        $db = $this->client('PG');
        $access = $this->access($db, SqlDialect::PgSql, <<<'XML'
<mapper namespace="Test\Generated\PgJson" textSubstitution="raw">
  <select id="read" resultType="array">
    SELECT #{v}::int AS n, ('{"a":1}'::jsonb ?? #{key})::int AS found,
           ('{"b":2}'::jsonb ??| ARRAY[#{key},'b'])::int AS any_key, #{v}${cast} AS again
  </select>
</mapper>
XML);
        self::assertSame([['n' => 7, 'found' => 1, 'any_key' => 1, 'again' => 7]], $access->read(v: 7, key: 'a', cast: '::int'));
        self::assertSame([['n' => 8, 'found' => 0, 'any_key' => 1, 'again' => 8]], $access->read(v: 8, key: 'c', cast: '::int'));
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $test = Query::raw('SELECT ?::jsonb ?? ?', ['{"a":1}', 'a'], SqlDialect::PgSql);
        $query = Query::select('n', SqlDialect::PgSql)->from('(SELECT 7 AS n) t')->where('(?)', [$test]);
        self::assertSame([['n' => 7]], $query->fetchAll($db));
        self::assertSame([[
            'SELECT n FROM (SELECT 7 AS n) t WHERE (SELECT :__qbs0___qbr0::jsonb ?? :__qbs0___qbr1)',
            ['__qbs0___qbr0' => '{"a":1}', '__qbs0___qbr1' => 'a'],
        ]], $calls);
    }

    public function testSessionVariablesRemainAvailableOnMySqlAndMariaDb(): void
    {
        $db = $this->client('MYSQL');
        $db->update('SET @example = 2');
        $target = $db->providerCapabilities()->dialect;
        $access = $this->access($db, $target, <<<'XML'
<mapper namespace="Test\Generated\SessionVariables">
  <select id="read" resultType="array">SELECT @example + #{id} AS a, @@session.autocommit AS b</select>
  <select id="variable" resultType="array" textSubstitution="raw">SELECT @${name} + #{id} AS a</select>
</mapper>
XML);
        $row = $access->read(id: 7)[0];
        self::assertSame(9, (int)$row['a']);
        self::assertSame((int)$db->select('SELECT @@session.autocommit AS b')[0]['b'], (int)$row['b']);
        self::assertSame(9, (int)$access->variable(name: 'example', id: 7)[0]['a']);
        $auto = $this->access($db, null, <<<'XML'
<mapper namespace="Test\Generated\SessionExpression">
  <select id="read" resultType="array" textSubstitution="raw">SELECT ${expression} + #{id} AS a</select>
</mapper>
XML);
        self::assertSame(9, (int)$auto->read(expression: '@example', id: 7)[0]['a']);
    }

    public function testPostgresNestedCommentsAcrossPlanningAndExecution(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE samples ("offset" INT, tenant_id INT)');
        $db->insert('INSERT INTO samples VALUES (8, 2), (11, 3)');
        $access = $this->access($db, SqlDialect::PgSql, <<<'XML'
<mapper namespace="Test\Generated\PgSamples" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" applyTenantScope="false" resultType="array">SELECT 5 /* a /* b */ #{ghost} */ + #{n} AS value</select>
  <select id="deep" applyTenantScope="false" resultType="array">SELECT 5 /* a /* b /* c */ */ WHERE :id ${field} */ + #{n}::int AS value</select>
  <select id="either" resultType="array">
    SELECT s.offset FROM samples s WHERE s.offset = #{id} /* a /* b */ don't */ OR s.offset = 11
  </select>
  <select id="find" resultType="array">
    SELECT s.offset FROM samples s /* a /* b */ ORDER BY fake */
    <if test="threshold != null"> WHERE s.offset &gt; #{threshold}</if> ORDER BY s.offset
  </select>
</mapper>
XML);
        $expected = $db->select('SELECT 5 /* a /* b */ #{ghost} */ + :n AS value', ['n' => 7]);
        self::assertSame(12, (int)$expected[0]['value']);
        self::assertSame($expected, $access->read(7));
        self::assertSame($expected, $access->deep(7));
        $grouped = $db->select('SELECT s.offset FROM samples s WHERE (s.offset = 8 OR s.offset = 11) AND tenant_id = 3');
        self::assertSame([11], array_map('intval', array_column($grouped, 'offset')));
        self::assertSame($grouped, $access->either(id: 8, tenant: 3));
        foreach ([null, 5, 9] as $threshold) {
            $sql = 'SELECT s.offset FROM samples s WHERE tenant_id = 2'
                . ($threshold === null ? '' : ' AND s.offset > :threshold') . ' ORDER BY s.offset';
            self::assertSame($db->select($sql, $threshold === null ? null : compact('threshold')),
                $access->find(tenant: 2, threshold: $threshold));
        }
    }

    private function access(PdoClient $db, ?SqlDialect $dialect, string $xml): object
    {
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $dialect);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return new $mapping->symbols->dataAccess($clients);
    }

    private function client(string $driver): PdoClient
    {
        if ($driver === 'SQLITE') {
            return new PdoClient(new SqliteAccess([]));
        }
        $params = ServerDatabase::parameters($driver === 'PG' ? 'pgsql' : 'mysql');
        return new PdoClient($driver === 'PG' ? new PgSqlPdoAccess($params) : new MySqlPdoAccess($params));
    }
}
