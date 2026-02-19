<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use PHPUnit\Framework\TestCase;

final class DbE2ePolicyScopeKeysetTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_policy_posts';

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testPolicyScopeKeysetWithPostgres(): void
    {
        $params = $this->pgParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_PG_HOST, ARCHETYPE_TEST_PG_DB, ARCHETYPE_TEST_PG_USER to run Postgres e2e test.');
        }

        $registry = new ClientRegistry();
        $registry->registerPdoPg('default', $params);

        $this->runScenario($registry);
    }

    public function testPolicyScopeKeysetWithMySql(): void
    {
        $params = $this->mysqlParams();
        if ($params === null) {
            $this->markTestSkipped('Set ARCHETYPE_TEST_MYSQL_HOST (or _SOCKET), ARCHETYPE_TEST_MYSQL_DB, ARCHETYPE_TEST_MYSQL_USER to run MySQL e2e test.');
        }

        $registry = new ClientRegistry();
        $registry->registerPdoMy('default', $params);

        $this->runScenario($registry);
    }

    private function runScenario(ClientRegistry $registry): void
    {
        $this->resetTable($registry);
        $this->seedRows($registry);

        $mapper = $this->createMapper($registry);
        $scopeClass = 'Archetype\\E2E\\PolicyScopeKeyset\\PostScope';
        $pageClass = 'Archetype\\E2E\\PolicyScopeKeyset\\PostKeyset';

        $scope = new $scopeClass(10);

        $firstPage = new $pageClass();
        $firstPage = $this->invokeFluent($firstPage, 'limit', [2]);
        $firstRows = $mapper->findVisiblePosts($scope, $firstPage);
        $this->assertSame([6, 4], $this->extractIds($firstRows));

        $nextPage = new $pageClass();
        $nextPage = $this->invokeFluent($nextPage, 'limit', [2]);
        if (method_exists($nextPage, 'afterId')) {
            $nextPage = $this->invokeFluent($nextPage, 'afterId', [4]);
        } else {
            $nextPage = $this->invokeFluent($nextPage, 'after', [['id' => 4]]);
        }
        $nextRows = $mapper->findVisiblePosts($scope, $nextPage);
        $this->assertSame([2], $this->extractIds($nextRows));
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (' .
            'id INTEGER PRIMARY KEY, ' .
            'author_id INTEGER NOT NULL, ' .
            'status VARCHAR(32) NOT NULL, ' .
            'title VARCHAR(255) NOT NULL' .
            ')'
        );
    }

    private function seedRows(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update(
            "INSERT INTO " . self::TABLE . " (id, author_id, status, title) VALUES " .
            "(1, 10, 'draft', 'draft-a'), " .
            "(2, 10, 'published', 'pub-a'), " .
            "(3, 11, 'published', 'pub-b'), " .
            "(4, 10, 'published', 'pub-c'), " .
            "(5, 10, 'archived', 'arch-a'), " .
            "(6, 10, 'published', 'pub-d')"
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
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-policy-scope-keyset.xml');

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

    /**
     * @param list<object> $rows
     * @return list<int>
     */
    private function extractIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row->id;
        }
        return $ids;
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
}
