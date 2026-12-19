<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Diagnostics\SqlDiagnostics;
use PHPUnit\Framework\TestCase;
use Test\Support\SqliteAccess;

final class SqlDiagnosticsTest extends TestCase
{
    private ClientRegistry $clients;
    private PdoClient $db;

    protected function setUp(): void
    {
        $this->db = new PdoClient(new SqliteAccess([]));
        $this->clients = new ClientRegistry();
        $this->clients->register('default', fn() => $this->db);
    }

    public function testPreparationSharesTheStaticPlanAndDoesNotRunTheInsert(): void
    {
        $this->db->update('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, name TEXT NOT NULL)');
        $xml = <<<'XML'
<mapper namespace="Test\Generated\PrepareProbe">
  <select id="read" resultType="array">SELECT #{user.id} AS one, #{user__id} AS two</select>
  <insert id="insertUser">
    INSERT INTO users (id, email, name) VALUES (#{user.id}, #{user.email}, #{user.name})
  </insert>
</mapper>
XML;
        $mapping = (new MappingCompiler())->compileXml($xml);
        foreach ([(new MapperXmlParser())->parseString($xml), $mapping] as $input) {
            self::assertSame(['errors' => [], 'warnings' => []], SqlDiagnostics::validate([$input], $this->clients));
        }
        self::assertSame([], $this->db->select('SELECT * FROM users'));
        $prepared = $mapping->sql['read']->standard;
        self::assertSame('SELECT :user__id_1 AS one, :user__id AS two', $prepared->sql);
        self::assertSame(['user__id_1' => 'user.id', 'user__id' => 'user__id'], $prepared->bindings);
        foreach ((new StubGenerator())->write($mapping, dirname(__DIR__, 2) . '/var/generated') as $path) {
            require_once $path;
        }
        $queries = [];
        $this->db->setLogger(static function (string $kind, string $sql, ?array $bind) use (&$queries): void {
            $queries[] = [$sql, $bind];
        });
        $access = new \Test\Generated\PrepareProbe\PrepareProbeDataAccess($this->clients);
        $user = (object)['id' => 7, 'email' => 'test@example.org', 'name' => 'Example'];
        self::assertSame([['one' => 7, 'two' => 8]], $access->read($user, 8));
        $access->insertUser($user);
        self::assertSame([$prepared->sql, ['user__id_1' => 7, 'user__id' => 8]], $queries[0]);
        self::assertSame($mapping->sql['insertUser']->standard->sql, $queries[1][0]);
        self::assertSame([(array)$user], $this->db->select('SELECT * FROM users'));
    }

    public function testInvalidStaticFiltersAndStatementsStillFail(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Invalid">
  <select id="filtered" resultType="array" globalFilter="missing = #{input.id}">SELECT 1</select>
  <select id="bad" resultType="array">SELECT FROM</select>
  <insert id="save">INSERT INTO t VALUES (1)<selectKey>SELECT FROM</selectKey></insert>
</mapper>
XML);
        $this->db->update('CREATE TABLE t(id int)');
        $strict = SqlDiagnostics::validate([$mapping], $this->clients, true);
        self::assertTrue($strict['stopped']);
        self::assertCount(1, $strict['errors']);
        self::assertStringContainsString('select filtered', $strict['errors'][0]);
        self::assertStringContainsString('missing', $strict['errors'][0]);
        $all = SqlDiagnostics::validate([$mapping], $this->clients);
        self::assertCount(3, $all['errors']);
        self::assertStringContainsString('select bad', $all['errors'][1]);
        self::assertStringContainsString('selectKey', $all['errors'][2]);
        self::assertSame([], $this->db->select('SELECT * FROM t'));
    }

    public function testInvocationDependentShapesGiveNamedWarnings(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
<mapper namespace="Test\Dynamic">
  <select id="dynamic" resultType="array">SELECT 1 <if test="flag">WHERE 1 = 1</if></select>
  <select id="substituted" resultType="array" textSubstitution="identifier">SELECT ${field}</select>
</mapper>
XML);
        $report = SqlDiagnostics::validate([$mapping], $this->clients, true);
        self::assertSame([], $report['errors']);
        self::assertCount(2, $report['warnings']);
        self::assertStringContainsString('select dynamic: dynamic SQL skipped', $report['warnings'][0]);
        self::assertStringContainsString('select substituted: text substitution', $report['warnings'][1]);
    }
}
