<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\MySqlPdoAccess;
use Archetype\Database\PdoClient;
use Archetype\Database\PgSqlPdoAccess;
use Archetype\Database\SqlDialect;
use PHPUnit\Framework\TestCase;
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

    public function testPostgresNestedCommentsAcrossPlanningAndExecution(): void
    {
        $db = $this->client('PG');
        $db->update('CREATE TEMPORARY TABLE samples ("offset" INT, tenant_id INT)');
        $db->insert('INSERT INTO samples VALUES (8, 2), (11, 3)');
        $access = $this->access($db, SqlDialect::PgSql, <<<'XML'
<mapper namespace="Test\Generated\PgSamples" tenantColumn="tenant_id" tenantParam="tenant">
  <select id="read" applyTenantScope="false" resultType="array">SELECT 5 /* a /* b */ #{ghost} */ + #{n} AS value</select>
  <select id="deep" applyTenantScope="false" resultType="array">SELECT 5 /* a /* b /* c */ */ WHERE :id ${field} */ + #{n}::int AS value</select>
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
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $file) {
            require_once $file;
        }
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return new $mapping->symbols->dataAccess($clients);
    }

    private function client(string $driver): PdoClient
    {
        if ($driver === 'SQLITE') {
            return new PdoClient(new SqliteAccess([]));
        }
        $env = static fn(string $key) => getenv("ARCHETYPE_TEST_{$driver}_{$key}");
        $params = array_filter([
            'host' => $env('HOST'), 'port' => $env('PORT'), 'dbname' => $env('DB'),
            'username' => $env('USER'), 'password' => $env('PASS'), 'sslmode' => $env('SSLMODE'),
            'charset' => $env('CHARSET'), 'unix_socket' => $env('SOCKET'),
        ], static fn($value) => $value !== false && $value !== '');
        if (!isset($params['dbname'], $params['username']) || (!isset($params['host']) && !isset($params['unix_socket']))) {
            self::markTestSkipped("{$driver} connection required");
        }
        return new PdoClient($driver === 'PG' ? new PgSqlPdoAccess($params) : new MySqlPdoAccess($params));
    }
}
