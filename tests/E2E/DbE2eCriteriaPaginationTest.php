<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\CriteriaPagination\CriteriaPaginationRegistry;
use Archetype\E2E\CriteriaPagination\UserCriteria;
use Archetype\E2E\CriteriaPagination\UserPage;
use Archetype\Mapper\SessionContext;
use Archetype\Query\Query;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;

final class DbE2eCriteriaPaginationTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_criteria_users';

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 2);
        $mapping = (new MappingCompiler())->compileFile($root . '/tests/fixtures/xml/e2e/e2e-criteria-pagination.xml');
        GeneratedClasses::load((new StubGenerator())->generate($mapping));
    }

    public function testCriteriaAndPaginationWithPostgres(): void
    {
        $params = $this->pgParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
        }

        $registry = new ClientRegistry();
        $logger = $this->sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry->registerPdoPg('default', $params);

        $this->runScenario($registry);
    }

    public function testCriteriaAndPaginationWithMySql(): void
    {
        $params = $this->mysqlParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
        }

        $registry = new ClientRegistry();
        $logger = $this->sqlLogger();
        if ($logger !== null) {
            $params['logger'] = $logger;
        }
        $registry->registerPdoMy('default', $params);

        $this->runScenario($registry);
    }

    private function runScenario(ClientRegistry $registry): void
    {
        $this->resetTable($registry);
        $this->seedRows($registry);

        $mapper = CriteriaPaginationRegistry::create($registry, new SessionContext());
        $criteria = (new UserCriteria())->orderByEmailAsc()->limit(2);
        self::assertSame(['a@example.com', 'b@example.com'], array_column($mapper->findByCriteria($criteria), 'email'));
        $criteria = (new UserCriteria())->orderByIdDesc()->offset(2);
        self::assertSame([2, 1], array_column($mapper->findByCriteria($criteria), 'id'));

        $page = new UserPage();
        self::assertSame([2, 3, 4], array_column($mapper->findByPage($page->offset(1)), 'id'));
        self::assertSame([2, 3], array_column($mapper->findByPage($page->limit(2)), 'id'));
        self::assertSame([3, 4], array_column($mapper->findByPage($page->page(2, 2)), 'id'));
        self::assertSame([], $mapper->findByPage($page->page(1, 0)));

        $client = $registry->get('default');
        $query = Query::select('id')->from(self::TABLE)->orderBy('id')->offset(1);
        self::assertSame([2, 3, 4], array_map('intval', array_column($query->fetchAll($client), 'id')));
        self::assertNull($query->limit(0)->fetchOne($client));
        self::assertSame([], $query->limit(-1)->fetchAll($client));
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (' .
            'id INTEGER PRIMARY KEY, ' .
            'email VARCHAR(255) NOT NULL, ' .
            'status VARCHAR(32) NOT NULL, ' .
            'created_at TIMESTAMP NOT NULL' .
            ')'
        );
    }

    private function seedRows(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update(
            "INSERT INTO " . self::TABLE . " (id, email, status, created_at) VALUES " .
            "(1, 'a@example.com', 'active', '2024-01-01 10:00:00'), " .
            "(2, 'b@example.com', 'inactive', '2024-01-02 10:00:00'), " .
            "(3, 'c@example.com', 'active', '2024-01-03 10:00:00'), " .
            "(4, 'd@example.com', 'active', '2024-01-04 10:00:00')"
        );
    }

    private function pgParams(): ?array
    {
        $host = getenv('ARCHETYPE_TEST_PG_HOST');
        $db = getenv('ARCHETYPE_TEST_PG_DB');
        $user = getenv('ARCHETYPE_TEST_PG_USER');
        if ($host === false || $db === false || $user === false) {
            return null;
        }

        $params = [
            'host' => $host,
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_PG_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        $port = getenv('ARCHETYPE_TEST_PG_PORT');
        if ($port !== false && $port !== '') {
            $params['port'] = (int)$port;
        }

        $sslmode = getenv('ARCHETYPE_TEST_PG_SSLMODE');
        if ($sslmode !== false && $sslmode !== '') {
            $params['sslmode'] = $sslmode;
        }

        return $params;
    }

    private function mysqlParams(): ?array
    {
        $db = getenv('ARCHETYPE_TEST_MYSQL_DB');
        $user = getenv('ARCHETYPE_TEST_MYSQL_USER');
        $host = getenv('ARCHETYPE_TEST_MYSQL_HOST');
        $socket = getenv('ARCHETYPE_TEST_MYSQL_SOCKET');
        if ($db === false || $user === false || ($host === false && $socket === false)) {
            return null;
        }

        $params = [
            'dbname' => $db,
            'username' => $user,
            'password' => (string)(getenv('ARCHETYPE_TEST_MYSQL_PASS') ?: ''),
            'connection_name' => 'default',
        ];

        if ($socket !== false && $socket !== '') {
            $params['unix_socket'] = $socket;
        } else {
            $params['host'] = $host;
            $port = getenv('ARCHETYPE_TEST_MYSQL_PORT');
            if ($port !== false && $port !== '') {
                $params['port'] = (int)$port;
            }
        }

        $charset = getenv('ARCHETYPE_TEST_MYSQL_CHARSET');
        if ($charset !== false && $charset !== '') {
            $params['charset'] = $charset;
        }

        return $params;
    }

    private function sqlLogger(): ?callable
    {
        $enabled = getenv('ARCHETYPE_TEST_SQL_LOG');
        if ($enabled === false || $enabled === '' || $enabled === '0') {
            return null;
        }
        return static function (
            string $kind,
            string $sql,
            ?array $bind,
            string $conn,
            ?float $durationMs
        ): void {
            $time = $durationMs !== null ? sprintf('%.3fms', $durationMs) : 'n/a';
            fwrite(STDERR, "[{$conn}] {$kind} {$time} {$sql} " . json_encode($bind) . PHP_EOL);
        };
    }
}
