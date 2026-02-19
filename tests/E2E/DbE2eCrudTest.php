<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\Parser\MapperXmlParser;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\User\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class DbE2eCrudTest extends TestCase
{
    private const string TABLE = 'archetype_e2e_users';

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testCrudWithPostgres(): void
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

        $this->runCrud($registry);
    }

    public function testCrudWithMySql(): void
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

        $this->runCrud($registry);
    }

    private function runCrud(ClientRegistry $registry): void
    {
        $this->resetTable($registry);

        $mapper = $this->createMapper($registry);
        $user = $this->makeUser(1, 'first@example.com', 'first');
        $mapper->insertUser($user);

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(1);
        $this->assertSame(1, $found->id);
        $this->assertSame('first@example.com', $found->email);
        $this->assertSame('first', $found->name);

        $user->email = 'second@example.com';
        $user->name = 'second';
        $mapper = $this->createMapper($registry);
        $mapper->updateUser($user, ['email' => true, 'name' => true]);

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(1);
        $this->assertSame('second@example.com', $found->email);
        $this->assertSame('second', $found->name);

        $mapper->deleteUser(1);
        $mapper = $this->createMapper($registry);
        $this->assertUserMissing($mapper, 1);

        $this->resetTable($registry);

        $uow = $this->createUnitOfWork($registry);
        $uowUser = $this->makeUser(2, 'uow@example.com', 'uow');
        $uow->add($uowUser);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(2);
        $this->assertSame('uow@example.com', $found->email);
        $this->assertSame('uow', $found->name);

        $uowUser->email = 'uow-updated@example.com';
        $uowUser->name = 'uow';
        $uow->persist($uowUser);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(2);
        $this->assertSame('uow-updated@example.com', $found->email);
        $this->assertSame('uow', $found->name);

        $uowUser->email = 'uow-should-stay@example.com';
        $uowUser->name = 'uow-updated';
        $uow->markDirty($uowUser, ['name']);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(2);
        $this->assertSame('uow-updated@example.com', $found->email);
        $this->assertSame('uow-updated', $found->name);

        $uow->remove($uowUser);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $this->assertUserMissing($mapper, 2);
    }

    private function resetTable(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::TABLE);
        $client->update(
            'CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY, email VARCHAR(255) NOT NULL, name VARCHAR(255) NOT NULL)'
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

    private function makeUser(int $id, string $email, string $name): User
    {
        $user = new User();
        $user->id = $id;
        $user->email = $email;
        $user->name = $name;
        return $user;
    }

    private function assertUserMissing(object $mapper, int $id): void
    {
        try {
            $mapper->getUser($id);
            $this->fail('Expected missing user to throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No rows returned', $e->getMessage());
        }
    }

    private function ensureGenerated(): void
    {
        if (self::$generated) {
            return;
        }

        $parser = new MapperXmlParser();
        $generator = new StubGenerator();
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-user.xml');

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
