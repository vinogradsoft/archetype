<?php
declare(strict_types=1);

namespace Test\Integration;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\Client;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Database\ProviderCapabilities;
use Archetype\Database\ProviderCapabilitiesProvider;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\PolicyScopeDialect;
use Test\Support\SqliteAccess;

interface ScopeClient extends Client, ProviderCapabilitiesProvider {}

/** @group security */
final class CodegenPolicyScopeDialectTest extends TestCase
{
    private const string MYSQL = "label = 'ab''c' OR kind = :kind";

    public static function targets(): iterable
    {
        yield 'auto' => [false];
        yield 'sqlite' => [true];
    }

    /** @dataProvider targets */
    public function testSqliteScopeKeepsBothBranchesWithinAllFilters(bool $fixed): void
    {
        PolicyScopeDialect::check(new PdoClient(new SqliteAccess([])), $fixed);
    }

    public static function profiles(): iterable
    {
        foreach (SqlDialect::cases() as $dialect) {
            $where = match ($dialect) {
                SqlDialect::Sqlite => PolicyScopeDialect::SQLITE,
                SqlDialect::PgSql => PolicyScopeDialect::POSTGRES,
                SqlDialect::MySql, SqlDialect::MariaDb => self::MYSQL,
            };
            yield "auto {$dialect->value}" => [$dialect, $where, false];
            yield "fixed {$dialect->value}" => [$dialect, $where, true];
        }
    }

    /** @dataProvider profiles */
    public function testOnlyAutoResolvesTheClientProfileOnceForAScopedRead(SqlDialect $dialect, string $where, bool $fixed): void
    {
        $client = $this->createMock(ScopeClient::class);
        $client->expects($fixed ? self::never() : self::once())->method('providerCapabilities')->willReturn(
            new ProviderCapabilities(true, true, true, true, true, true, true, $fixed ? null : $dialect),
        );
        $access = $this->access($client, $fixed ? $dialect : null);
        $calls = [];
        $client->method('select')->willReturnCallback(static function ($sql, $bind) use (&$calls): array {
            $calls[] = [$sql, $bind];
            return [];
        });
        $access->plain(7);
        $access->read(org: 7, scope: new PolicyScopeDialect(new SqlPolicyScope($where, ['kind' => 2])));
        self::assertSame([
            ['SELECT id FROM items WHERE org_id = :org', ['org' => 7]],
            ["SELECT id FROM items WHERE org_id = :org AND ({$where})", ['org' => 7, 'kind' => 2]],
        ], $calls);
    }

    public function testAutoUsesTheSameProfileForDynamicBindingsAndTheScope(): void
    {
        // The offset follows a comment opener on SQLite and two minus signs on MySQL.
        foreach ([SqlDialect::Sqlite, SqlDialect::MySql] as $dialect) {
            $client = $this->createMock(ScopeClient::class);
            $client->expects(self::once())->method('providerCapabilities')->willReturn(
                new ProviderCapabilities(true, true, true, true, true, true, true, $dialect),
            );
            $mysql = $dialect === SqlDialect::MySql;
            $where = $mysql ? self::MYSQL : PolicyScopeDialect::SQLITE;
            $sql = $mysql
                ? "SELECT id FROM items WHERE enabled = :input__enabled --2 + :input__offset\nAND org_id = :org\nAND ({$where})"
                : "SELECT id FROM items WHERE enabled = :input__enabled AND org_id = :org AND ({$where})";
            $input = ['enabled' => 1] + ($mysql ? ['offset' => -2] : []);
            $bind = ['input__enabled' => 1] + ($mysql ? ['input__offset' => -2] : []) + ['org' => 7, 'kind' => 2];
            $client->expects(self::once())->method('select')->with($sql, $bind)->willReturn([]);
            $scope = new PolicyScopeDialect(new SqlPolicyScope($where, ['kind' => 2]));
            self::assertSame([], $this->access($client, null)->variant(input: (object)$input, org: 7, scope: $scope));
        }
    }

    public function testUnknownClientsAcceptPortableConditionsAndRejectAmbiguousOnesBeforeExecution(): void
    {
        $unknown = $this->createMock(ScopeClient::class);
        $unknown->method('providerCapabilities')->willReturn(ProviderCapabilities::allEnabled());
        foreach ([$this->createMock(Client::class), $unknown] as $client) {
            $access = $this->access($client, null);
            $where = "kind = :kind OR label = '[public]'";
            $client->expects(self::once())->method('select')
                ->with("SELECT id FROM items WHERE org_id = :org AND ({$where})", ['org' => 7, 'kind' => 2])
                ->willReturn([['id' => 1]]);
            $portable = new PolicyScopeDialect(new SqlPolicyScope($where, ['kind' => 2]));
            self::assertSame([['id' => 1]], $access->read(org: 7, scope: $portable));
            foreach ([PolicyScopeDialect::SQLITE, PolicyScopeDialect::POSTGRES] as $where) {
                try {
                    $access->read(org: 7, scope: new PolicyScopeDialect(new SqlPolicyScope($where, ['kind' => 2])));
                    self::fail('Ambiguous scope reached the client');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString("'read'", $error->getMessage());
                    self::assertStringContainsString('--dialect', $error->getMessage());
                    self::assertStringNotContainsString($where, $error->getMessage());
                }
            }
        }
    }

    public function testUnknownDialectAlsoChecksTheTemplateAndOnlyActiveBranches(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())->method('select')
            ->with('SELECT id FROM items WHERE org_id = :org AND id = 2', ['org' => 7])
            ->willReturn([]);
        $access = $this->access($client, null);
        $scope = new PolicyScopeDialect(new SqlPolicyScope('id = 2'));
        self::assertSame([], $access->conditional(marked: false, org: 7, scope: $scope));
        foreach (['marked' => [], 'conditional' => ['marked' => true], 'filter' => ['active' => true]] as $method => $extra) {
            try {
                $access->$method(...($extra + ['org' => 7, 'scope' => $scope]));
                self::fail('Expected a dialect diagnostic before SELECT');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString("'{$method}'", $error->getMessage());
                self::assertStringContainsString('--dialect', $error->getMessage());
            }
        }
    }

    private function access(Client $client, ?SqlDialect $target): object
    {
        $name = 'ScopeSyntax' . ($target?->name ?? 'Auto');
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\\Generated\\{$name}" tenantColumn="org_id" tenantParam="org">
              <select id="plain" resultType="array">SELECT id FROM items</select>
              <select id="read" resultType="array" policyScopeParam="scope">SELECT id FROM items</select>
              <select id="variant" resultType="array" policyScopeParam="scope">
                SELECT id FROM items <where><if test="input != null">enabled = #{input.enabled} --2 + #{input.offset}</if></where>
              </select>
              <select id="marked" resultType="array" policyScopeParam="scope">SELECT [id] FROM items</select>
              <select id="conditional" resultType="array" policyScopeParam="scope">
                SELECT id FROM items <if test="marked"> WHERE [enabled] = 1</if>
              </select>
              <select id="filter" resultType="array" policyScopeParam="scope" globalFilter="[enabled] = 1">
                SELECT id FROM items <if test="active">WHERE visible = 1</if>
              </select>
            </mapper>
            XML, dialect: $target);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $client);
        return new $mapping->symbols->dataAccess($clients);
    }
}
