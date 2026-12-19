<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\UserRolesLink\Role;
use Archetype\E2E\UserRolesLink\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class DbE2eLinkTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users';
    private const string ROLE_TABLE = 'archetype_e2e_roles';
    private const string LINK_TABLE = 'archetype_e2e_user_roles';

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testLinkWithPostgres(): void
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

    public function testLinkWithMySql(): void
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
        $this->resetTables($registry);
        $this->seedRoles($registry);

        $uow = $this->createUnitOfWork($registry);
        $user = $this->makeUser(10, 'roles@example.com');
        $user->roles = [
            $this->makeRole(1, 'admin'),
            $this->makeRole(2, 'editor'),
        ];
        $uow->add($user);
        $uow->flush();

        $this->assertSame([1, 2], $this->linkRoleIds($registry, 10));
        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(10);
        $this->assertSame(['admin', 'editor'], $this->roleNames($found));

        $user->email = 'roles2@example.com';
        $user->roles = [
            $this->makeRole(2, 'editor'),
            $this->makeRole(3, 'viewer'),
        ];
        $uow->persist($user);
        $uow->flush();

        $this->assertSame([2, 3], $this->linkRoleIds($registry, 10));
        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(10);
        $this->assertSame(['editor', 'viewer'], $this->roleNames($found));
    }

    private function resetTables(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::LINK_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::ROLE_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::USER_TABLE);
        $client->update(
            'CREATE TABLE ' . self::USER_TABLE . ' (id INTEGER PRIMARY KEY, email VARCHAR(255) NOT NULL)'
        );
        $client->update(
            'CREATE TABLE ' . self::ROLE_TABLE . ' (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)'
        );
        $client->update(
            'CREATE TABLE ' . self::LINK_TABLE . ' (user_id INTEGER NOT NULL, role_id INTEGER NOT NULL)'
        );
    }

    private function seedRoles(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->insert(
            'INSERT INTO ' . self::ROLE_TABLE . ' (id, name) VALUES (1, ?), (2, ?), (3, ?)',
            ['admin', 'editor', 'viewer']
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

    private function createUnitOfWork(ClientRegistry $registry): UnitOfWork
    {
        $mapperRegistry = new MapperRegistry([
            User::class => fn() => $this->createMapper($registry),
        ]);

        $client = $registry->get('default');

        return new UnitOfWork(
            $mapperRegistry,
            $client->getTransactionManager()
        );
    }

    private function makeUser(int $id, string $email): User
    {
        $user = new User();
        $user->id = $id;
        $user->email = $email;
        return $user;
    }

    private function makeRole(int $id, string $name): Role
    {
        $role = new Role();
        $role->id = $id;
        $role->name = $name;
        return $role;
    }

    /** @return int[] */
    private function linkRoleIds(ClientRegistry $registry, int $userId): array
    {
        $client = $registry->get('default');
        $rows = $client->select(
            'SELECT role_id FROM ' . self::LINK_TABLE . ' WHERE user_id = ? ORDER BY role_id',
            [$userId]
        );
        return array_map(static fn(array $row): int => (int)$row['role_id'], $rows);
    }

    /** @return string[] */
    private function roleNames(User $user): array
    {
        $names = [];
        foreach ($user->roles as $role) {
            $names[] = $role->name;
        }
        sort($names);
        return $names;
    }

    private function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $compiler = new MappingCompiler();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-user-roles-link.xml');

        $this->assertFileExists($path);
        $mapping = $compiler->compileFile($path);
        $written = $generator->write($mapping, $this->rootPath('var/generated'));
        foreach ($written as $file) {
            require_once $file;
        }

        $context = new GeneratorContext();
        $baseName = $mapping->mapper->getClassPrefix() ?? $context->baseNameFromNamespace($mapping->mapper->getNamespace());
        self::$registryClass = $mapping->mapper->getNamespace() . '\\' . $baseName . 'Registry';
        self::$generated = true;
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
        if ($db === false || $user === false || (($host === false || $host === '') && ($socket === false || $socket === ''))) {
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
            $params['host'] = (string)$host;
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
        $flag = getenv('ARCHETYPE_TEST_SQL_LOG');
        if ($flag === false || $flag === '') {
            return null;
        }
        $format = getenv('ARCHETYPE_TEST_SQL_FORMAT') ?: 'plain';
        if ($format === 'json') {
            return static function (
                string $type,
                string $query,
                ?array $values,
                string $connection,
                float $durationMs
            ): void {
                echo json_encode([
                    'type' => $type,
                    'connection' => $connection,
                    'duration_ms' => $durationMs,
                    'query' => $query,
                    'values' => $values,
                ], JSON_UNESCAPED_SLASHES) . PHP_EOL;
            };
        }

        return static function (
            string $type,
            string $query,
            ?array $values,
            string $connection,
            float $durationMs
        ): void {
            $suffix = $durationMs > 0 ? sprintf(' %.3fms', $durationMs) : '';
            echo "[{$connection}] {$type}{$suffix} {$query}";
            if ($values !== null && $values !== []) {
                echo ' ' . json_encode($values, JSON_UNESCAPED_SLASHES);
            }
            echo PHP_EOL;
        };
    }

    private function rootPath(string $relative): string
    {
        $root = dirname(__DIR__, 2);
        return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $relative;
    }
}
