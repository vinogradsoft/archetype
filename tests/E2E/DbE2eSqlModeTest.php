<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\Database\MySqlPdoAccess;
use Archetype\Database\PdoClient;
use Archetype\Mapper\SessionContext;
use Archetype\Policy\PolicyScopeProvider;
use Archetype\Policy\SqlPolicyScope;
use Archetype\Sql\SqlDialect;
use PDO;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\PolicyScopeDialect;
use Test\Support\ServerDatabase;

interface SqlModeRows
{
    public function active(): array;
    public function labels(int $org, string $path): array;
    public function scoped(int $org, ?int $active, PolicyScopeProvider $scope): array;
}

/** @group security */
final class DbE2eSqlModeTest extends TestCase
{
    public static function preparations(): iterable
    {
        yield 'native' => [false];
        yield 'emulated' => [true];
    }

    /** @dataProvider preparations */
    public function testPoliciesSurviveModeChangesOnTheSameConnection(bool $emulate): void
    {
        $access = new MySqlPdoAccess(['emulate_prepares' => $emulate] + ServerDatabase::parameters('mysql'));
        $pdo = new PDO($access->getDsn(), $access->getUsername(), $access->getPassword(), $access->getOptions());
        $db = new PdoClient($access, statementCacheSize: 16, pdoFactory: static fn() => $pdo);
        self::assertSame($emulate, (bool)$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
        $pdo->exec('CREATE TEMPORARY TABLE mode_rows (id INT PRIMARY KEY, org_id INT, active INT, label VARCHAR(20), kind INT)');
        $pdo->exec(<<<'SQL'
            INSERT INTO mode_rows VALUES
            (1, 7, 1, 'ab''c', 0), (2, 7, 1, NULL, 2), (3, 8, 1, NULL, 2),
            (4, 7, 0, NULL, 2), (5, 7, 1, NULL, 0)
            SQL);
        $initial = $this->modes($pdo);
        $base = array_diff($initial, ['NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES']);
        $change = $pdo->prepare('SET SESSION sql_mode = ?');
        $targets = [null, SqlDialect::MySql];
        if ($db->providerCapabilities()->dialect === SqlDialect::MariaDb) {
            $targets[] = SqlDialect::MariaDb;
        }
        try {
            foreach ($targets as $target) {
                $rows = $this->repository($db, $target);
                foreach ([[], ['NO_BACKSLASH_ESCAPES'], ['ANSI_QUOTES'], ['NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES'], []] as $flags) {
                    $expected = array_merge($base, $flags);
                    $change->execute([implode(',', $expected)]);
                    self::assertEqualsCanonicalizing($expected, $this->modes($pdo));
                    $this->checkReads($rows, $db, $pdo);
                }
            }
        } finally {
            $change->execute([implode(',', $initial)]);
            self::assertSame($initial, $this->modes($pdo));
        }
    }

    /** @return list<string> */
    private function modes(PDO $pdo): array
    {
        $modes = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        return $modes === '' ? [] : explode(',', $modes);
    }

    private function selectCount(PDO $pdo): int
    {
        return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetchColumn(1);
    }

    private function repository(PdoClient $db, ?SqlDialect $target): SqlModeRows
    {
        $name = 'ModeRows' . ($target?->name ?? 'Auto');
        $mapping = (new MappingCompiler())->compileXml(<<<XML
            <mapper namespace="Test\\Generated\\{$name}" interface="Test\E2E\SqlModeRows"
                    tenantColumn="org_id" tenantParam="org">
              <select id="active" resultType="array" applyTenantScope="false" globalFilter="active = 1">
                SELECT id FROM mode_rows ORDER BY id
              </select>
              <select id="labels" resultType="array">
                SELECT id, #{path} AS path, #{path} AS repeated FROM mode_rows ORDER BY id
              </select>
              <select id="scoped" resultType="array" policyScopeParam="scope">
                SELECT id FROM mode_rows <where><if test="active != null">active = #{active}</if></where> ORDER BY id
              </select>
            </mapper>
            XML, dialect: $target);
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
        $clients = new ClientRegistry();
        $clients->register('default', static fn() => $db);
        return new ($mapping->symbols->repository)(($mapping->symbols->registry)::create($clients, new SessionContext()));
    }

    private function checkReads(SqlModeRows $rows, PdoClient $db, PDO $pdo): void
    {
        $calls = [];
        $db->setLogger(static function ($kind, $sql, $bind) use (&$calls): void {
            $calls[] = [$sql, $bind];
        });
        $before = $db->statementCacheStats();
        $path = "O'Brien \"dir\"\\{$before['hits']}\\";
        $where = "label = 'ab''c' OR kind = :kind";
        $scope = new PolicyScopeDialect(new SqlPolicyScope($where, ['kind' => 2]));
        try {
            $count = $this->selectCount($pdo);
            $active = $rows->active();
            $labels = $rows->labels(7, $path);
            $visible = $rows->scoped(7, 1, $scope);
            $all = $rows->scoped(7, null, $scope);
            $after = $db->statementCacheStats();
            foreach (["label = 'ab\'c'", 'label = "ab\"c"'] as $literal) {
                $ambiguous = new PolicyScopeDialect(new SqlPolicyScope($literal . ' OR kind = :kind', ['kind' => 2]));
                try {
                    $rows->scoped(7, 1, $ambiguous);
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('sql_mode', $error->getMessage());
                    self::assertStringContainsString('scoped', $error->getMessage());
                    continue;
                }
                self::fail('Expected a policy error before calling the client');
            }
            // The server also counts direct PDO reads that bypass the client logger.
            self::assertSame($count + 4, $this->selectCount($pdo));
            self::assertSame($after, $db->statementCacheStats());
        } finally {
            $db->setLogger(null);
        }
        // query() for the unbound read, three prepared statements, then only cache hits.
        self::assertSame(3, $after['misses']);
        self::assertSame($before['hits'] + ($before['misses'] === 0 ? 0 : 3), $after['hits']);
        $head = 'SELECT id FROM mode_rows WHERE ';
        $tail = "org_id = :org AND ({$where}) ORDER BY id";
        self::assertSame([
            [$head . 'active = 1 ORDER BY id', null],
            ['SELECT id, :path AS path, :path AS repeated FROM mode_rows WHERE org_id = :org ORDER BY id', ['path' => $path, 'org' => 7]],
            [$head . 'active = :active AND ' . $tail, ['active' => 1, 'org' => 7, 'kind' => 2]],
            [$head . $tail, ['org' => 7, 'kind' => 2]],
        ], $calls);
        self::assertSame(array_fill(0, 4, $path), array_column($labels, 'path'));
        self::assertSame(array_column($labels, 'path'), array_column($labels, 'repeated'));
        foreach ([
            [$active, 'active = ?', [1], [1, 2, 3, 5]],
            [$labels, 'org_id = ?', [7], [1, 2, 4, 5]],
            [$visible, 'org_id = ? AND active = ? AND (label = ? OR kind = ?)', [7, 1, "ab'c", 2], [1, 2]],
            [$all, 'org_id = ? AND (label = ? OR kind = ?)', [7, "ab'c", 2], [1, 2, 4]],
        ] as [$actual, $predicate, $params, $ids]) {
            $reference = $pdo->prepare($head . $predicate . ' ORDER BY id');
            $reference->execute($params);
            self::assertSame($ids, $reference->fetchAll(PDO::FETCH_COLUMN));
            self::assertSame($ids, array_column($actual, 'id'));
        }
    }
}
