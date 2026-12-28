<?php
declare(strict_types=1);

namespace Test\Support;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Sql\SqlDialect;
use PHPUnit\Framework\Assert;
use Test\Generated\ScopeRows\Criteria;
use Test\Generated\ScopeRows\Fields;
use Test\Generated\ScopeRows\Page;

final class ScopeRow
{
    public int $id;
}

interface ScopedRows
{
    public function read(int $org, int $visible, bool $deleted, PolicyScopeProvider $scope): array;
    public function control(int $org, int $visible, bool $deleted, PolicyScopeProvider $scope): array;
    public function search(
        int $org, int $visible, bool $deleted, PolicyScopeProvider $scope, ?int $enabled,
        Fields $fields, Criteria $criteria, Page $page,
    ): array;
}

/** Compare each generated read with an explicitly grouped query on the same connection. */
final readonly class PolicyScopeDialect implements PolicyScopeProvider
{
    public const string SQLITE = "[a'b] = 'ab''c' OR [c'd] = :kind";
    public const string POSTGRES = <<<'SQL'
        E'a'
        'b\'c'::text = label OR kind = :kind OR E'f\'x' = 'f'
        SQL;

    public function __construct(private SqlPolicyScope $scope) {}

    public function providePolicyScope(): SqlPolicyScope
    {
        return $this->scope;
    }

    private static function seed(PdoClient $db, bool $sqlite): void
    {
        $columns = $sqlite ? "[a'b] VARCHAR(20), [c'd] INT" : 'label VARCHAR(20), kind INT';
        $db->update("CREATE TEMPORARY TABLE scope_rows (
            id INT PRIMARY KEY, org_id INT, enabled INT, visible INT, deleted_at INT, {$columns}
        )");
        $db->insert(<<<'SQL'
            INSERT INTO scope_rows VALUES
              (1, 7, 1, 1, NULL, 'ab''c', 0), (2, 7, 1, 1, NULL, NULL, 2),
              (3, 8, 1, 1, NULL, NULL, 2),    (4, 7, 1, 0, NULL, NULL, 2),
              (5, 7, 1, 1, 9, NULL, 2),       (6, 7, 0, 1, NULL, NULL, 2),
              (7, 7, 1, 1, NULL, NULL, 0),    (8, 8, 1, 1, NULL, 'ab''c', 0)
            SQL);
    }

    private static function repository(ClientRegistry $clients, SqlDialect $dialect, bool $fixed, string $marker): ScopedRows
    {
        $prefix = $dialect->name . ($fixed ? 'Fixed' : 'Auto');
        $lock = $dialect === SqlDialect::Sqlite ? '' : 'lock="update"';
        $xml = <<<XML
            <mapper namespace="Test\Generated\ScopeRows" classPrefix="{$prefix}" interface="Test\Support\ScopedRows"
                    tenantColumn="org_id" tenantParam="org" globalFilter="visible = #{visible}" softDeleteColumn="deleted_at">
              <resultMap id="Row" type="Test\Support\ScopeRow"><id property="id" column="id"/></resultMap>
              <projection id="Fields" resultMap="Row"><field name="id" column="id"/></projection>
              <criteria id="Criteria" resultMap="Row"><field name="id" column="id" ops="gt"/><sort name="id" column="id"/></criteria>
              <pagination id="Page"/>
              <select id="read" resultType="array" policyScopeParam="scope" withDeletedParam="deleted">
                SELECT id FROM scope_rows WHERE enabled = 1 ORDER BY id
              </select>
              <select id="control" resultType="array" policyScopeParam="scope" withDeletedParam="deleted">
                SELECT id FROM scope_rows WHERE enabled = 1{$marker} ORDER BY id
              </select>
              <select id="search" resultMap="Row" policyScopeParam="scope" withDeletedParam="deleted"
                      projection="Fields" criteria="Criteria" pagination="Page" {$lock}>
                SELECT /*projection*/ FROM scope_rows <where><if test="enabled != null">enabled = #{enabled}</if></where>
              </select>
            </mapper>
            XML;
        $target = $fixed ? $dialect : null;
        $compiler = new MappingCompiler();
        $draft = (new MapperXmlParser())->parseDraft($xml, dialect: $target);
        $compiler->validateDraft($draft);
        $mapping = $compiler->compileDraft($draft);
        $generator = new StubGenerator();
        $files = $generator->generate($mapping);
        Assert::assertSame($generator->generate($compiler->compileXml($xml, dialect: $target))->all(), $files->all());
        GeneratedClasses::load($files);
        return new ($mapping->symbols->repository)(($mapping->symbols->registry)::create($clients, new SessionContext()));
    }

    public static function check(PdoClient $db, bool $fixed): void
    {
        $dialect = $db->providerCapabilities()->dialect;
        $sqlite = $dialect === SqlDialect::Sqlite;
        self::seed($db, $sqlite);
        $where = match ($dialect) {
            SqlDialect::Sqlite => self::SQLITE,
            SqlDialect::PgSql => self::POSTGRES,
            SqlDialect::MySql, SqlDialect::MariaDb => "label = 'ab''c' OR kind = :kind",
        };
        // Only the control has dialect markers in the mapper. Auto treats a bare dollar tag as a SQLite parameter.
        $marker = match (true) {
            $sqlite => ' AND [enabled] = 1',
            $fixed && $dialect === SqlDialect::PgSql => ' AND $$x$$ = \'x\'',
            default => ' AND \'$$x$$\' = \'$$x$$\'',
        };
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        $access = self::repository($clients, $dialect, $fixed, $marker);
        $scope = new self(new SqlPolicyScope($where, [':kind' => 2]));
        $bind = ['visible' => 1, 'org' => 7];
        $scoped = $bind + ['kind' => 2];
        $base = 'SELECT id FROM scope_rows WHERE enabled = 1';
        $filters = 'org_id = :org AND visible = :visible';
        $live = $filters . ' AND deleted_at IS NULL';
        $tail = " AND ({$where}) ORDER BY id";

        self::compare($db, "{$base}{$marker} AND {$live}{$tail}", $scoped, [1, 2], fn() => $access->control(7, 1, false, $scope));
        self::compare($db, "{$base} AND {$live} ORDER BY id", $bind, [1, 2, 7],
            fn() => $access->read(7, 1, false, new self(SqlPolicyScope::none())));
        self::compare($db, "{$base} AND {$live}{$tail}", $scoped, [1, 2], fn() => $access->read(7, 1, false, $scope));
        self::compare($db, "{$base} AND {$filters}{$tail}", $scoped, [1, 2, 5], fn() => $access->read(7, 1, true, $scope));
        self::compare($db, "{$base} AND {$live}{$tail}", ['visible' => 1, 'org' => 8, 'kind' => 2], [3, 8],
            fn() => $access->read(8, 1, false, $scope));
        self::compare($db, "{$base} AND {$live}{$tail}", ['visible' => 0, 'org' => 7, 'kind' => 2], [4],
            fn() => $access->read(7, 0, false, $scope));

        $clients->withTransaction(['default'], static function () use ($db, $access, $scope, $scoped, $live, $where, $sqlite): void {
            $fields = (new Fields())->selectId();
            $criteria = (new Criteria())->whereIdGt(0)->orderByIdAsc();
            $page = (new Page())->limit(3);
            $head = 'SELECT id AS "id" FROM scope_rows WHERE ';
            $tail = "{$live} AND ({$where}) AND id > :__crit1 ORDER BY id ASC LIMIT 3" . ($sqlite ? '' : "\nFOR UPDATE");
            $bind = $scoped + ['__crit1' => 0];
            self::compare($db, $head . 'enabled = :enabled AND ' . $tail, ['enabled' => 1] + $bind, [1, 2],
                fn() => $access->search(7, 1, false, $scope, 1, $fields, $criteria, $page));
            self::compare($db, $head . $tail, $bind, [1, 2, 6],
                fn() => $access->search(7, 1, false, $scope, null, $fields, $criteria, $page));
        });
    }

    private static function compare(PdoClient $db, string $sql, array $bind, array $ids, callable $read): void
    {
        $calls = [];
        $db->setLogger(static function ($kind, $query, $values) use (&$calls): void {
            $calls[] = [$query, $values];
        });
        try {
            $actual = $read();
        } finally {
            $db->setLogger(null);
        }
        $expected = $db->select($sql, $bind);
        Assert::assertSame($ids, array_column($expected, 'id'));
        Assert::assertSame($ids, array_column($actual, 'id'));
        Assert::assertSame([[$sql, $bind]], $calls);
    }
}
