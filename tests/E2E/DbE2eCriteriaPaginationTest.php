<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class DbE2eCriteriaPaginationTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_criteria_users';

    private static bool $generated = false;
    private static ?string $registryClass = null;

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

        $mapper = $this->createMapper($registry);
        $criteriaClass = 'Archetype\\E2E\\CriteriaPagination\\UserCriteria';
        $criteria = new $criteriaClass();
        $criteria = $this->invokeFluent($criteria, 'orderByEmailAsc');
        $criteria = $this->invokeFluent($criteria, 'limit', [2]);
        $users = $mapper->findByCriteria($criteria);

        $this->assertNotEmpty($users);
        $this->assertLessThanOrEqual(2, count($users));
        foreach ($users as $user) {
            $this->assertNotSame('', (string)$user->email);
        }

        $pageClass = 'Archetype\\E2E\\CriteriaPagination\\UserPage';
        $page = new $pageClass();
        if (method_exists($pageClass, 'page')) {
            $ref = new \ReflectionMethod($pageClass, 'page');
            if ($ref->isStatic()) {
                /** @var object $staticPage */
                $staticPage = $pageClass::page(1, 2);
                $page = $staticPage;
            } else {
                /** @var object $instancePage */
                $instancePage = $page->page(1, 2);
                $page = $instancePage;
            }
        }
        $page = $this->invokeFluent($page, 'limit', [2]);
        $page = $this->invokeFluent($page, 'offset', [1]);
        $pagedUsers = $mapper->findByPage($page);

        $this->assertCount(2, $pagedUsers);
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

    private function createMapper(ClientRegistry $registry): object
    {
        $this->ensureGenerated();
        $registryClass = self::$registryClass;
        if ($registryClass === null) {
            throw new \RuntimeException('Generated registry class was not resolved.');
        }
        return $registryClass::create($registry);
    }

    private function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-criteria-pagination.xml');

        $this->assertFileExists($path);
        $mapper = $parser->parseFile($path);
        $written = $generator->write($mapper, $this->rootPath('var/generated'));
        foreach ($written as $file) {
            require_once $file;
        }

        $context = new GeneratorContext();
        $baseName = $mapper->getClassPrefix() ?? $context->baseNameFromNamespace($mapper->getNamespace());
        self::$registryClass = $mapper->getNamespace() . '\\' . $baseName . 'Registry';
        self::$generated = true;
    }

    private function invokeFluent(object $target, string $method, array $args = []): object
    {
        if (!method_exists($target, $method)) {
            return $target;
        }
        $result = $target->{$method}(...$args);
        return is_object($result) ? $result : $target;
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

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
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
