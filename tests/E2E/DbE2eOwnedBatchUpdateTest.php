<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Codegen\Generator\GeneratorContext;
use Archetype\Codegen\Generator\StubGenerator;
use Archetype\Codegen\MappingCompiler;
use Archetype\Database\ClientRegistry;
use Archetype\E2E\UserProjects\Project;
use Archetype\E2E\UserProjects\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;

final class DbE2eOwnedBatchUpdateTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users';
    private const string PROJECT_TABLE = 'archetype_e2e_projects';

    private static bool $generated = false;
    private static ?string $registryClass = null;

    public function testOwnedBatchUpdateWithPostgres(): void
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

    public function testOwnedBatchUpdateWithMySql(): void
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

        $writer = $this->createMapper($registry);
        $maps = new MapperRegistry([User::class => $writer]);
        $tx = $registry->get('default')->getTransactionManager();
        $uow = new UnitOfWork($maps, $tx);
        $user = $this->makeUser(10, 'owned@example.com');
        $user->projects = [
            $this->makeProject(100, $user->id, 'alpha'),
            $this->makeProject(101, $user->id, 'beta'),
        ];
        $uow->add($user);
        $uow->flush();
        foreach ($user->projects as $project) {
            $key = (string)$project->id;
            self::assertSame($project, $maps->getIdentityMap()->get(Project::class, $key));
            self::assertSame($writer->snapshotEntity($project), $maps->getSnapshotMap()->get(Project::class, $key));
        }

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(10);
        $this->assertSame('owned@example.com', $found->email);
        $this->assertSame(['alpha', 'beta'], $this->projectNames($found));

        $user->email = 'owned-updated@example.com';
        $user->projects[0]->name = 'alpha-2';
        $user->projects[1]->name = 'beta-2';
        $uow->markDirty($user, ['email']);
        $uow->flush();

        $mapper = $this->createMapper($registry);
        $found = $mapper->getUser(10);
        $this->assertSame('owned-updated@example.com', $found->email);
        $this->assertSame(['alpha-2', 'beta-2'], $this->projectNames($found));
        foreach ($user->projects as $project) {
            $key = (string)$project->id;
            self::assertSame($project, $maps->getIdentityMap()->get(Project::class, $key));
            self::assertSame($writer->snapshotEntity($project), $maps->getSnapshotMap()->get(Project::class, $key));
        }

        // A detached replacement must not leave the old managed child visible in this session.
        $copy = clone $user;
        $copy->projects = [$this->makeProject(100, $user->id, 'temporary')];
        $tx->beginTransaction();
        try {
            $writer->updateGraph($copy);
            self::assertNull($maps->getIdentityMap()->get(Project::class, '100'));
            self::assertSame('temporary', $maps->getSnapshotMap()->get(Project::class, '100')['name']);
            self::assertSame($user->projects[1], $maps->getIdentityMap()->get(Project::class, '101'));
            self::assertSame(['beta-2', 'temporary'], $this->projectNames($this->createMapper($registry)->getUser(10)));
        } finally {
            $tx->rollBack();
        }
        self::assertSame($user->projects[0], $maps->getIdentityMap()->get(Project::class, '100'));
        self::assertSame('alpha-2', $maps->getSnapshotMap()->get(Project::class, '100')['name']);
        self::assertSame(['alpha-2', 'beta-2'], $this->projectNames($this->createMapper($registry)->getUser(10)));
    }

    private function resetTables(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::PROJECT_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::USER_TABLE);
        $client->update(
            'CREATE TABLE ' . self::USER_TABLE . ' (id INTEGER PRIMARY KEY, email VARCHAR(255) NOT NULL)'
        );
        $client->update(
            'CREATE TABLE ' . self::PROJECT_TABLE . ' (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, name VARCHAR(255) NOT NULL)'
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

    private function makeUser(int $id, string $email): User
    {
        $user = new User();
        $user->id = $id;
        $user->email = $email;
        return $user;
    }

    private function makeProject(int $id, int $userId, string $name): Project
    {
        $project = new Project();
        $project->id = $id;
        $project->userId = $userId;
        $project->name = $name;
        return $project;
    }

    /** @return string[] */
    private function projectNames(User $user): array
    {
        $names = [];
        foreach ($user->projects as $project) {
            $names[] = $project->name;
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
        $path = $this->rootPath('tests/fixtures/xml/e2e/e2e-user-projects.xml');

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
