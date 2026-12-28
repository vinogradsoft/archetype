<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Cache\ArrayL2CacheFactory;
use Archetype\Cache\RegionsConfiguration;
use Archetype\Cache\StatisticsCacheLogger;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\MappingException;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Query\RawExpression;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\PolicyScopeDialect;

interface ModeClient extends Client, ProviderCapabilitiesProvider {}

interface ModeAttributeRows
{
    #[Select("SELECT id FROM items WHERE label = 'ab\\'c'", resultType: 'array')]
    public function read(): array;
}

/** @group security */
final class CodegenMySqlPolicyModeTest extends TestCase
{
    private const string TEMPLATE = <<<'SQL'
        SELECT id, org_id, 'a\' , ' ORDER BY id --
        ' AS label FROM demo_posts ORDER BY id -- '
        SQL;

    public static function staticPolicies(): iterable
    {
        foreach ([null, SqlDialect::MySql, SqlDialect::MariaDb] as $dialect) {
            $name = $dialect?->value ?? 'auto';
            foreach ([
                'filter' => ['globalFilter="active = 1"', ''],
                'tenant' => ['tenantColumn="org_id" tenantParam="org"', ''],
                'deleted' => ['softDeleteColumn="deleted_at"', ''],
                'optional' => ['softDeleteColumn="deleted_at"', 'withDeletedParam="all"'],
                'scope' => ['', 'policyScopeParam="scope"'],
            ] as $kind => [$mapper, $options]) {
                yield "{$name} {$kind}" => [$dialect, $mapper, $options, self::TEMPLATE];
            }
            yield "{$name} double quotes" => [$dialect, '', 'globalFilter="active = 1"', str_replace("'", '"', self::TEMPLATE)];
            if ($dialect !== null) {
                yield "{$name} hash" => [$dialect, '', 'globalFilter="active = 1"', str_replace('--', '#', self::TEMPLATE)];
                yield "{$name} after a placeholder" => [$dialect, '', 'globalFilter="active = 1"',
                    "SELECT #{id}, 'ab\'c' FROM items"];
                yield "{$name} filter literal" => [$dialect, '', 'globalFilter="label = \'ab\\\'c\'"', 'SELECT id FROM items'];
            }
        }
    }

    /** @dataProvider staticPolicies */
    public function testRejectsModeDependentPoliciesInPartialAndCompleteMappings(
        ?SqlDialect $dialect, string $mapper, string $options, string $sql,
    ): void {
        $xml = <<<XML
            <mapper namespace="Test\Generated\Mode" {$mapper}>
              <select id="read" resultType="array" {$options}>{$sql}</select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml, dialect: $dialect);
        foreach ([
            fn() => $compiler->validateDraft($draft),
            fn() => $compiler->compileDraft($draft),
            fn() => $compiler->compileXml($xml, dialect: $dialect),
        ] as $check) {
            try {
                $check();
                self::fail('Expected validation before generating SQL');
            } catch (MappingException $error) {
                self::assertSame('read', $error->statementId);
                self::assertSame(2, $error->xmlLine);
                self::assertStringContainsString('sql_mode', $error->getMessage());
                self::assertStringContainsString('bind', strtolower($error->getMessage()));
                self::assertStringNotContainsString($sql, $error->getMessage());
            }
        }
    }

    public function testHybridAttributeInheritsTheXmlPolicy(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('sql_mode');
        (new MappingCompiler())->compileXml(
            '<mapper namespace="Test\Generated\Mode" globalFilter="active = 1"/>',
            interface: ModeAttributeRows::class, hybrid: new Mapper('Test\Generated\Mode'), dialect: SqlDialect::MySql,
        );
    }

    public static function writes(): iterable
    {
        yield 'scoped UPDATE' => ['tenantColumn="tenant" tenantParam="org"', <<<'XML'
            <update id="save">UPDATE items SET label = 'ab\'c' WHERE id = #{id}</update>
            XML];
        yield 'scoped DELETE' => ['tenantColumn="tenant" tenantParam="org"', <<<'XML'
            <delete id="save">DELETE FROM items WHERE label = 'ab\'c'</delete>
            XML];
        yield 'audit' => ['auditUpdatedAtColumn="changed"', <<<'XML'
            <insert id="save">INSERT INTO items (label) VALUES ('ab\'c')</insert>
            XML];
        yield 'scoped selectKey' => ['globalFilter="active = 1"', <<<'XML'
            <insert id="save">INSERT INTO items (label) VALUES (#{label})
              <selectKey resultType="int">SELECT id FROM items WHERE label = 'ab\'c'</selectKey>
            </insert>
            XML];
        yield 'selectKey inherits the filter' => ['globalFilter="label = \'ab\\\'c\'"', <<<'XML'
            <insert id="save">INSERT INTO items (label) VALUES (#{label})
              <selectKey resultType="int">SELECT id FROM items WHERE label = #{label}</selectKey>
            </insert>
            XML];
    }

    /** @dataProvider writes */
    public function testRejectsAmbiguousWritePoliciesBeforeTheWrite(string $policy, string $body): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('sql_mode');
        (new MappingCompiler())->compileXml(
            "<mapper namespace=\"Test\\Generated\\Mode\" {$policy}>{$body}</mapper>", dialect: SqlDialect::MariaDb,
        );
    }

    public function testDynamicWriteChecksItsActiveSqlAndLeavesBoundValuesAlone(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\ModeWrite" tenantColumn="org_id" tenantParam="org">
              <update id="rename">
                UPDATE items SET label = #{label} WHERE id = #{id}
                <if test="check">AND label = 'ab\'c'</if>
              </update>
            </mapper>
            XML, dialect: SqlDialect::MariaDb);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('update')->with(
            'UPDATE items SET label = :label WHERE id = :id AND org_id = :org',
            ['org' => 7, 'label' => "ab\'c", 'id' => 1],
        )->willReturn(['rowCount' => 1]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $access = new ($mapping->symbols->dataAccess)($clients);
        $access->rename(label: "ab\'c", id: 1, org: 7, check: false);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sql_mode');
        $access->rename(label: 'new', id: 1, org: 7, check: true);
    }

    public function testOnlyEffectivePoliciesRequireModeIndependentQuotes(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\ModeOptOut" globalFilter="active = 1" tenantColumn="org_id" tenantParam="org">
              <select id="read" resultType="array" applyGlobalFilter="false" applyTenantScope="false">
                SELECT id FROM items WHERE label = 'ab\'c'
              </select>
            </mapper>
            XML;
        $compiler = new MappingCompiler();
        $plan = $compiler->compileXml($xml, dialect: SqlDialect::MySql)->statement('read')->sql;
        self::assertSame("SELECT id FROM items WHERE label = 'ab\'c'", $plan->primary->sql);
        foreach ([SqlDialect::Sqlite, SqlDialect::PgSql] as $dialect) {
            $scoped = str_replace(["ab\'c", ' applyTenantScope="false"'], ['a\\', ''], $xml);
            $plan = $compiler->compileXml($scoped, dialect: $dialect)->statement('read')->sql;
            self::assertSame("SELECT id FROM items WHERE label = 'a\' AND org_id = :org", $plan->primary->sql);
        }
    }

    public function testModeIndependentQuotesAndBindingsStayStatic(): void
    {
        $xml = <<<'XML'
            <mapper namespace="Test\Generated\StableQuotes" globalFilter="active = #{visible}">
              <select id="read" resultType="array">
                SELECT 'C:\\' AS path, 'say \"hi\"' AS text, #{user.id} AS id FROM items
                WHERE label = 'O''Brien' ORDER BY id
              </select>
            </mapper>
            XML;
        foreach ([null, SqlDialect::MySql, SqlDialect::MariaDb] as $target) {
            $mapping = (new MappingCompiler())->compileXml($xml, dialect: $target);
            $plan = $mapping->statement('read')->sql;
            $variant = $plan->forDialect($target ?? SqlDialect::MySql);
            self::assertTrue($variant->isLiteral());
            self::assertSame(<<<'SQL'
                SELECT 'C:\\' AS path, 'say \"hi\"' AS text, :user__id AS id FROM items
                    WHERE label = 'O''Brien' AND active = :visible ORDER BY id
                SQL, $variant->sql);
            self::assertSame(['user__id' => 'user.id', 'visible' => 'visible'], $variant->bindings);
            self::assertFalse($plan->checkMySqlPolicyQuotes);
            self::assertFalse($plan->useClientSyntax);
        }
    }

    public function testAutoAllowsLateTrailingBackslashesOnSqliteAndPostgres(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\LatePath" tenantColumn="org_id" tenantParam="org">
              <select id="read" resultType="array" policyScopeParam="scope">SELECT id FROM items</select>
            </mapper>
            XML);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $where = "label = 'C:\' OR kind = :kind";
        $scope = new PolicyScopeDialect(new SqlPolicyScope($where, ['kind' => 2]));
        foreach ([SqlDialect::Sqlite, SqlDialect::PgSql] as $dialect) {
            $client = $this->createMock(ModeClient::class);
            $client->expects(self::once())->method('providerCapabilities')->willReturn(
                new ProviderCapabilities(true, true, true, true, true, true, true, $dialect),
            );
            $client->expects(self::once())->method('select')
                ->with("SELECT id FROM items WHERE org_id = :org AND ({$where})", ['org' => 7, 'kind' => 2])
                ->willReturn([]);
            $clients = new ClientRegistry();
            $clients->register('default', static fn() => $client);
            $access = new ($mapping->symbols->dataAccess)($clients);
            self::assertSame([], $access->read(scope: $scope, org: 7));
        }
    }

    public static function clients(): iterable
    {
        yield 'auto mysql' => [null, SqlDialect::MySql];
        yield 'auto mariadb' => [null, SqlDialect::MariaDb];
        yield 'auto unknown' => [null, null];
        yield 'mysql unknown' => [SqlDialect::MySql, null];
        yield 'mariadb unknown' => [SqlDialect::MariaDb, null];
    }

    /** @dataProvider clients */
    public function testLateSqlIsCheckedBeforeCallingTheClient(?SqlDialect $target, ?SqlDialect $reported): void
    {
        $name = 'LateMode' . ($target?->name ?? 'Auto');
        $xml = str_replace('LateMode', $name, <<<'XML'
            <mapper namespace="Test\Generated\LateMode" tenantColumn="org_id" tenantParam="org">
              <select id="read" resultType="array" policyScopeParam="scope">SELECT id FROM items</select>
              <select id="byText" resultType="array" textSubstitution="raw">SELECT id FROM items WHERE ${condition}</select>
              <select id="branch" resultType="array" textSubstitution="raw">
                SELECT id FROM items <if test="flag"> WHERE ${condition}</if>
              </select>
            </mapper>
            XML);
        $mapping = (new MappingCompiler())->compileXml($xml, dialect: $target);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $client = $this->createMock(ModeClient::class);
        $client->method('providerCapabilities')->willReturn(new ProviderCapabilities(true, true, true, true, true, true, true, $reported));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $access = new ($mapping->symbols->dataAccess)($clients);
        $client->expects(self::once())->method('select')->with('SELECT id FROM items WHERE org_id = :org', ['org' => 7])->willReturn([]);
        $predicate = "label = 'ab\'c'";
        self::assertSame([], $access->branch(flag: false, condition: $predicate, org: 7));
        foreach ([
            fn() => $access->read(scope: new PolicyScopeDialect(new SqlPolicyScope($predicate)), org: 7),
            fn() => $access->byText(condition: $predicate, org: 7),
            fn() => $access->byText(condition: new RawExpression($predicate . ' AND id = :id', ['id' => 1]), org: 7),
            fn() => $access->branch(flag: true, condition: str_replace("'", '"', $predicate), org: 7),
        ] as $call) {
            $failure = null;
            try {
                $call();
            } catch (\RuntimeException $error) {
                $failure = $error;
            }
            self::assertNotNull($failure);
            self::assertStringContainsString($reported === null && $target === null ? 'dialect' : 'sql_mode', $failure->getMessage());
            self::assertStringNotContainsString('label', $failure->getMessage());
        }
    }

    public function testOnlyActiveDynamicFragmentsAreCheckedBeforeResultCacheAccess(): void
    {
        $mapping = (new MappingCompiler())->compileXml(<<<'XML'
            <mapper namespace="Test\Generated\ModeCache" globalFilter="active = 1">
              <select id="listRows" resultType="array" cacheTtl="60">
                SELECT id FROM items <if test="extra">WHERE label = 'ab\'c'</if>
              </select>
              <select id="loop" resultType="array" cacheTtl="60">
                SELECT id FROM items WHERE label IN
                <foreach collection="names" item="name" open="(" close=")" separator=", 'ab\'c', ">#{name}</foreach>
              </select>
              <select id="trimmed" resultType="array" cacheTtl="60">
                SELECT id FROM items <trim prefix="WHERE label = 'ab\'c' AND"><if test="extra">id = 1</if></trim>
              </select>
            </mapper>
            XML, dialect: SqlDialect::MySql);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $client = $this->createMock(ModeClient::class);
        $client->expects(self::never())->method('providerCapabilities');
        $client->expects(self::once())->method('select')->with('SELECT id FROM items WHERE active = 1', null)->willReturn([['id' => 1]]);
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        $factory = new ArrayL2CacheFactory(new RegionsConfiguration());
        $log = new StatisticsCacheLogger();
        $create = static fn() => new ($mapping->symbols->dataAccess)($clients, $factory, $log);
        self::assertSame([['id' => 1]], $create()->listRows(false));
        $before = $log->summary();
        $reader = $create();
        foreach (['listRows' => true, 'loop' => ['a', 'b'], 'trimmed' => true] as $method => $value) {
            try {
                $reader->$method($value);
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('sql_mode', $error->getMessage());
                self::assertStringContainsString($method, $error->getMessage());
                continue;
            }
            self::fail('Expected active SQL to be checked before the cache lookup');
        }
        self::assertSame($before, $log->summary());
        self::assertSame([['id' => 1]], $reader->listRows(false));
        self::assertSame(1, $log->summary()['hits']);
    }
}
