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
use Archetype\Mapper\SessionContext;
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
    public function testWindowOrderAndOuterPageRespectTheSamePolicies(string $driver, bool $fixed): void
    {
        $db = $this->client($driver);
        $db->update('CREATE TEMPORARY TABLE metrics (id INT, tenant_id INT, enabled INT, deleted_at INT)');
        $db->insert('INSERT INTO metrics VALUES (1, 2, 1, NULL), (2, 1, 1, NULL), (3, 1, 1, NULL),'
            . ' (4, 1, 0, NULL), (5, 1, 1, 7)');
        $name = 'WindowOrders' . $driver . ($fixed ? 'Fixed' : 'Auto');
        $source = $driver === 'MYSQL' ? 'metrics AS `over`' : '(SELECT * FROM metrics) over';
        $head = "SELECT id, ROW_NUMBER() OVER w AS seq FROM $source";
        $tail = ' WINDOW w AS (ORDER BY id) ORDER BY id DESC LIMIT 1';
        $access = $this->access($db, $fixed ? $db->providerCapabilities()->dialect : null, <<<XML
            <mapper namespace="Test\\Generated\\{$name}" tenantColumn="tenant_id" tenantParam="org"
                    globalFilter="enabled = #{enabled}" softDeleteColumn="deleted_at">
              <select id="ordered" resultType="array">{$head}{$tail}</select>
              <select id="dynamic" resultType="array">{$head}<if test="page">{$tail}</if></select>
            </mapper>
            XML);
        $sql = $head . ' WHERE tenant_id = :org AND enabled = :enabled AND deleted_at IS NULL' . $tail;
        $values = ['enabled' => 1, 'org' => 1];
        $expected = $db->select($sql, $values);
        self::assertSame([3], array_map('intval', array_column($expected, 'id')));
        self::assertSame([2], array_map('intval', array_column($expected, 'seq')));
        $calls = [];
        $db->setLogger(static function ($kind, $query, $bind) use (&$calls): void {
            $calls[] = [$query, $bind];
        });
        self::assertSame($expected, $access->ordered(...$values));
        self::assertSame($expected, $access->dynamic(...($values + ['page' => true])));
        self::assertSame([[$sql, $values], [$sql, $values]], $calls);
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

    public function testDollarIdentifiersKeepMySqlFamilyPredicatesGrouped(): void
    {
        $db = $this->client('MYSQL');
        $dialect = $db->providerCapabilities()->dialect;
        // Unlike MariaDB, MySQL 8.4 forbids a second dollar in a name starting with one.
        $column = $dialect === SqlDialect::MariaDb ? '$metric$' : '$metric';
        $db->update("CREATE TEMPORARY TABLE sensors (id INT, tenant_id INT, $column INT)");
        $db->insert('INSERT INTO sensors VALUES (1, 1, 7), (2, 2, 7), (3, 1, 9)');
        $expected = $db->select("SELECT id FROM sensors WHERE ($column = 7 OR $column = 9) AND tenant_id = 1 ORDER BY id");
        self::assertSame([1, 3], array_map('intval', array_column($expected, 'id')));
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\SensorTARGET" tenantColumn="tenant_id" tenantParam="org" textSubstitution="raw">
              <select id="byValue" resultType="array">
                SELECT id FROM sensors WHERE COLUMN = #{a} OR COLUMN = #{b} ORDER BY id
              </select>
              <select id="optional" resultType="array">
                SELECT id FROM sensors <where><if test="both">COLUMN = #{a} OR COLUMN = #{b}</if></where> ORDER BY id
              </select>
            </mapper>
            XML;
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        foreach (['Fixed' => $dialect, 'Auto' => null] as $suffix => $target) {
            // Auto templates cannot contain a direct SQLite $name parameter. Supply trusted SQL
            // with the client's syntax when the mapper is shared between drivers.
            $mapper = str_replace(['TARGET', 'COLUMN'], [$suffix, $target === null ? '${column}' : $column], $xml);
            $access = $this->access($db, $target, $mapper);
            $values = ['a' => 7, 'b' => 9, 'org' => 1];
            $args = $values + ($target === null ? ['column' => $column] : []);
            foreach (['byValue' => [], 'optional' => ['both' => true]] as $method => $options) {
                self::assertSame($expected, $access->$method(...($args + $options)));
                self::assertSame([
                    "SELECT id FROM sensors WHERE ($column = :a OR $column = :b) AND tenant_id = :org ORDER BY id",
                    $values,
                ], end($calls));
            }
        }
        $query = Query::select('id', $dialect)->from('sensors')
            ->where("$column = ? OR $column = ?", [7, 9])->where('tenant_id = ?', [1])->orderBy('id');
        self::assertSame($expected, $query->fetchAll($db));
        self::assertCount(5, $calls);
    }

    public function testPostgresSlotLookalikesKeepBindingsAndMandatoryFilters(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE quotes (id INT, price$1 INT, tenant_id INT, enabled INT)');
        $db->insert('INSERT INTO quotes VALUES (1, 12, 1, 1), (2, 13, 2, 1), (2, 14, 1, 0)');
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\PgNumbersTARGET" textSubstitution="raw"
                    tenantColumn="tenant_id" tenantParam="org" globalFilter="enabled = 1">
              <sql id="predicate"> FROM quotes WHERE id = #{a} OR id = #{b} ORDER BY id</sql>
              <select id="literal" resultType="array">
                SELECT price$1 AS n, '$10' AS label<include refid="predicate"/>
              </select>
              <select id="dynamic" resultType="array">
                SELECT <foreach collection="parts">${item}</foreach> AS n, '$10' AS label<include refid="predicate"/>
              </select>
              <select id="expression" resultType="array">
                SELECT ${expr} AS n, ${label} AS label<include refid="predicate"/>
              </select>
            </mapper>
            XML;
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $tail = ' FROM quotes WHERE (id = :a OR id = :b) AND tenant_id = :org AND enabled = 1 ORDER BY id';
        $bind = ['a' => 1, 'b' => 2, 'org' => 1];
        $expr = new RawExpression('price$1 + :v::int + :v', [':v' => 3], SqlDialect::PgSql);
        foreach (['Auto' => null, 'Fixed' => SqlDialect::PgSql] as $suffix => $target) {
            $access = $this->access($db, $target, str_replace('TARGET', $suffix, $xml));
            $rows = [['n' => 12, 'label' => '$10']];
            self::assertSame($rows, $access->literal(...$bind));
            self::assertSame($rows, $access->dynamic(...($bind + ['parts' => ['price', '$', '1']])));
            $call = ['SELECT price$1 AS n, \'$10\' AS label' . $tail, $bind];
            self::assertSame([$call, $call], array_slice($calls, -2));
            $label = '$tag$cost $2$tag$';
            self::assertSame([['n' => 18, 'label' => 'cost $2']], $access->expression(...($bind + compact('expr', 'label'))));
            self::assertSame([
                'SELECT price$1 + :__text_0_0_v::int + :__text_0_0_v AS n, ' . $label . ' AS label' . $tail,
                $bind + ['__text_0_0_v' => 3],
            ], end($calls));
            foreach ([
                fn() => $access->dynamic(...($bind + ['parts' => ['$', '', '1']])),
                fn() => $access->expression(...($bind + ['expr' => '$2', 'label' => $label])),
            ] as $invalid) {
                try {
                    $invalid();
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('parameter', $error->getMessage());
                    continue;
                }
                self::fail('Expected rejection before execution');
            }
        }
        self::assertCount(6, $calls);
    }

    public function testPostgresGroupedColumnNamesUseTheSurvivingPrefix(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE prices (id INT, price$10 INT, price$0 INT, price0 INT)');
        $db->insert('INSERT INTO prices VALUES (1, 57, 8, 5), (2, 91, 9, 4)');
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\GroupedPricesTARGET" textSubstitution="raw">
              <sql id="tail"> AS n FROM prices WHERE id = #{id}</sql>
              <select id="loop" resultType="array">SELECT price<foreach collection="parts">${item}</foreach><include refid="tail"/></select>
              <select id="opened" resultType="array">SELECT <foreach collection="parts" open="price">${item}</foreach><include refid="tail"/></select>
              <select id="branch" resultType="array">SELECT price<if test="active">$<if test="wide">1</if></if>0<include refid="tail"/></select>
              <select id="trimmed" resultType="array">SELECT ${name}<trim prefixOverrides=",">,<foreach collection="parts">${item}</foreach></trim><include refid="tail"/></select>
            </mapper>
            XML;
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $parts = ['$', '1', '0'];
        $expected = [];
        foreach (['Fixed' => SqlDialect::PgSql, 'Auto' => null] as $suffix => $target) {
            $access = $this->access($db, $target, str_replace('TARGET', $suffix, $xml));
            self::assertSame([['n' => 57]], $access->loop(parts: $parts, id: 1));
            self::assertSame([['n' => 57]], $access->opened(parts: $parts, id: 1));
            self::assertSame([['n' => 57]], $access->trimmed(name: 'price', parts: $parts, id: 1));
            self::assertSame([['n' => 57]], $access->branch(active: true, wide: true, id: 1));
            self::assertSame([['n' => 8]], $access->branch(active: true, wide: false, id: 1));
            self::assertSame([['n' => 5]], $access->branch(active: false, wide: true, id: 1));
            foreach (['$10', '$10', '$10', '$10', '$0', '0'] as $ending) {
                $expected[] = ['SELECT price' . $ending . ' AS n FROM prices WHERE id = :id', ['id' => 1]];
            }
            try {
                $access->trimmed(name: '', parts: $parts, id: 1);
                self::fail('Missing diagnostic for an independent $10');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('parameter', $error->getMessage());
            }
            self::assertSame($expected, $calls);
        }
    }

    public function testPostgresContinuedEscapeStringsKeepTheirLineBreakAndFollowingBinding(): void
    {
        $db = $this->client('PG');
        $literal = <<<'SQL'
            E'cost '
            '\'$10\''
            SQL;
        $tail = ' AS label, n FROM (VALUES (7), (9)) t(n) WHERE n = ';
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\ContinuedTARGET" textSubstitution="raw">
              <select id="label" resultType="array">SELECT EXPR AS label, n FROM (VALUES (7), (9)) t(n) WHERE n = #{n}</select>
              <select id="dynamic" resultType="array">SELECT ${expr} AS label, n FROM (VALUES (7), (9)) t(n)<if test="n != null"> WHERE n = #{n}</if></select>
            </mapper>
            XML;
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $rows = [['label' => "cost '$10'", 'n' => 7]];
        $expected = [];
        foreach (['Fixed' => SqlDialect::PgSql, 'Auto' => null] as $suffix => $target) {
            $source = str_replace(['TARGET', 'EXPR'], [$suffix, $target === null ? '${expr}' : $literal], $xml);
            $access = $this->access($db, $target, $source);
            $args = $target === null ? ['expr' => $literal] : [];
            self::assertSame($rows, $access->label(...($args + ['n' => 7])));
            $expected[] = ['SELECT ' . $literal . $tail . ':n', ['n' => 7]];
            foreach ([$literal, str_replace("\n", " -- currency\n", $literal)] as $expr) {
                self::assertSame($rows, $access->dynamic(expr: $expr, n: 7));
                $expected[] = ['SELECT ' . $expr . $tail . ':n', ['n' => 7]];
            }
        }
        self::assertSame($expected, $calls);
    }

    public function testPostgresDriverBindsOnlyTheValueAfterAContinuedEscapeString(): void
    {
        $db = $this->client('PG');
        $access = $this->access($db, SqlDialect::PgSql, <<<'XML'
            <mapper namespace="Test\Generated\PgDriverLiteral">
              <select id="read" resultType="array">SELECT E'cost '
            '\'$10 :n ? #{hidden} ${text} -- label\'' AS label, #{n}::int AS n</select>
            </mapper>
            XML);
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $sql = <<<'SQL'
            SELECT E'cost '
            '\'$10 :n ? #{hidden} ${text} -- label\'' AS label, :n::int AS n
            SQL;
        $label = 'cost \'$10 :n ? #{hidden} ${text} -- label\'';
        $before = $db->statementCacheStats();
        foreach ([7, 9] as $n) {
            self::assertSame([compact('label', 'n')], $access->read(n: $n));
        }
        self::assertSame([[$sql, ['n' => 7]], [$sql, ['n' => 9]]], $calls);
        self::assertSame($before['misses'] + 1, $db->statementCacheStats()['misses']);
        self::assertSame($before['hits'] + 1, $db->statementCacheStats()['hits']);
    }

    public function testPostgresOptionalBindingDoesNotChangeTheReturnedLiteral(): void
    {
        $clients = ServerDatabase::registry('pgsql');
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\PgOptionalBinding">
              <select id="label" resultType="array">SELECT E'cost ' -- currency
            '\'$10 :rate\'' AS label FROM (VALUES (7)) AS sample(n)<if test="active"> WHERE n = #{n}</if></select>
            </mapper>
            XML, dialect: SqlDialect::PgSql);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $mapper = ($mapping->symbols->registry)::create($clients, new SessionContext());
        $db = $clients->get('default');
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $results = [];
        foreach ([true, false, true] as $active) {
            $results[] = $mapper->label(active: $active, n: 7);
        }
        $sql = "SELECT E'cost '  \n'\\'$10 :rate\\'' AS label FROM (VALUES (7)) AS sample(n)";
        $bound = [$sql . ' WHERE n = :n', ['n' => 7]];
        self::assertSame([$bound, [$sql, null], $bound], $calls);
        self::assertSame(1, $db->statementCacheStats()['misses']);
        self::assertSame(1, $db->statementCacheStats()['hits']);
        self::assertSame(1, $db->statementCacheStats()['size']);
        self::assertSame(array_fill(0, 3, [['label' => "cost '$10 :rate'"]]), $results);
    }

    public static function postgresDirectLiterals(): iterable
    {
        foreach (['native' => false, 'emulated' => true] as $mode => $emulate) {
            foreach (['$10 :rate', '$10 ?', '$10 :rate ?'] as $text) {
                yield "$mode $text" => [$emulate, $text];
            }
        }
    }

    /** @dataProvider postgresDirectLiterals */
    public function testPostgresDirectReadsPreservePlaceholderText(bool $emulate, string $text): void
    {
        $params = ['emulate_prepares' => $emulate] + ServerDatabase::parameters('pgsql');
        $db = new PdoClient(new PgSqlPdoAccess($params));
        $sql = "SELECT E'cost ' -- currency\n'\\'{$text}\\'' AS label";
        $label = "cost '{$text}'";
        $before = $db->statementCacheStats();
        foreach ([null, []] as $bind) {
            self::assertSame([['label' => $label]], $db->select($sql, $bind));
            self::assertSame([['label' => $label]], iterator_to_array($db->selectStream($sql, $bind)));
            self::assertSame([$label], iterator_to_array($db->selectStream($sql, $bind, firstColumn: true)));
        }
        self::assertSame($before, $db->statementCacheStats());
    }

    public function testPostgresLineCommentEndsBeforeTheBindingEvenWithBareCarriageReturn(): void
    {
        $db = $this->client('PG');
        foreach (["\n", "\r\n", "\r"] as $eol) {
            $sql = "SELECT 'a\rb' AS label -- note{$eol}, :n::int AS n";
            self::assertSame([['label' => "a\rb", 'n' => 7]], $db->select($sql, ['n' => 7]));
        }
    }

    public function testPostgresDollarQuotedCommentTextDoesNotHideTheFollowingBinding(): void
    {
        $db = $this->client('PG');
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $expected = [];
        $examples = ['$$' => "--\r", '$tag$' => "C:\\tmp ' /*", '$тег$' => '-- $10 :rate ?', '$q$' => 'x$tag'];
        foreach ($examples as $tag => $label) {
            $sql = 'SELECT ' . $tag . $label . $tag . ' AS label';
            $query = Query::raw($sql . ', ?::int AS n', [7], SqlDialect::PgSql);
            self::assertSame([['label' => $label]], $db->select($sql));
            self::assertSame([['label' => $label, 'n' => 7]], $db->select((string)$query, $query->getBindParams()));
            $expected[] = [$sql, null];
            $expected[] = [$sql . ', :__qbr0::int AS n', ['__qbr0' => 7]];
        }
        self::assertSame($expected, $calls);
    }

    public function testPostgresOptionalBindingKeepsJsonOperatorsAndQuotedQuestionMarksDistinct(): void
    {
        $sql = <<<'SQL'
            SELECT '{"n":1}'::jsonb ?? 'n' AS present, '??' AS a, $$??$$ AS b, E'cost '
            '\'?? :rate\'' AS label /* ?? */
            SQL;
        $rows = [['present' => true, 'a' => '??', 'b' => '??', 'label' => "cost '?? :rate'"]];
        foreach ([false, true] as $emulate) {
            $params = ['emulate_prepares' => $emulate] + ServerDatabase::parameters('pgsql');
            $db = new PdoClient(new PgSqlPdoAccess($params));
            $calls = [];
            $db->setLogger(static function ($kind, $query, $bind) use (&$calls): void {
                $calls[] = [$query, $bind];
            });
            $bound = $sql . ' WHERE :n::int = 7';
            self::assertSame($rows, $db->select($bound, ['n' => 7]));
            self::assertSame($rows, $db->select($sql));
            self::assertSame($rows, iterator_to_array($db->selectStream($sql, [])));
            self::assertSame([[$bound, ['n' => 7]], [$sql, null], [$sql, []]], $calls);
        }
    }

    public function testPostgresTrimCanLeaveACastAfterRemovingAColon(): void
    {
        $db = $this->client('PG');
        $access = $this->access($db, SqlDialect::PgSql, <<<'XML'
            <mapper namespace="Test\Generated\PgTrimCast">
              <select id="pick" resultType="array">SELECT 1<trim prefixOverrides=":">:::int</trim> AS n</select>
            </mapper>
            XML);
        self::assertSame([['n' => 1]], $access->pick());
    }

    public function testPostgresNationalDollarTagsProtectLiteralContents(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE sensors (id INT, tenant_id INT)');
        $db->insert('INSERT INTO sensors VALUES (1, 1), (2, 2)');
        $literal = '$Тэг$ WHERE  label :unused $Тэг$';
        $expected = $db->select("SELECT id, ' WHERE  label :unused ' AS label FROM sensors WHERE tenant_id = 1 ORDER BY id");
        self::assertSame([1], array_map('intval', array_column($expected, 'id')));
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\TagTARGET" tenantColumn="tenant_id" tenantParam="org">
              <select id="labels" resultType="array" textSubstitution="raw">
                SELECT id, EXPR AS label FROM sensors <if test="sort">ORDER BY id</if>
              </select>
            </mapper>
            XML;
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        foreach (['Auto' => null, 'Fixed' => SqlDialect::PgSql] as $suffix => $target) {
            $mapper = str_replace(['TARGET', 'EXPR'], [$suffix, $target === null ? '${expr}' : $literal], $xml);
            $access = $this->access($db, $target, $mapper);
            $args = $target === null ? ['expr' => $literal] : [];
            self::assertSame($expected, $access->labels(...($args + ['org' => 1, 'sort' => true])));
            self::assertSame(["SELECT id, $literal AS label FROM sensors WHERE tenant_id = :org ORDER BY id", ['org' => 1]], end($calls));
        }
        self::assertCount(2, $calls);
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
