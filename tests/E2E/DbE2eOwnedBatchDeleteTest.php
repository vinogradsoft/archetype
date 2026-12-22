<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\E2E\UserProjects\Project;
use Archetype\E2E\UserProjects\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eOwnedBatchDeleteTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users';
    private const string PROJECT_TABLE = 'archetype_e2e_projects';

    private static ?string $registryClass = null;

    public function testOwnedBatchDeleteWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'));
    }

    public function testOwnedBatchDeleteWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'));
    }

    private function runScenario(ClientRegistry $registry): void
    {
        $this->resetTables($registry);

        $uow = $this->createUnitOfWork($registry);
        $user = $this->makeUser(77, 'batch-delete@example.com');
        $user->projects = [
            $this->makeProject(770, $user->id, 'one'),
            $this->makeProject(771, $user->id, 'two'),
        ];
        $uow->add($user);
        $uow->flush();

        $uow->remove($user);
        $uow->flush();

        $client = $registry->get('default');
        $users = $client->select('SELECT COUNT(*) AS total FROM ' . self::USER_TABLE);
        $projects = $client->select('SELECT COUNT(*) AS total FROM ' . self::PROJECT_TABLE);

        $this->assertSame(0, (int)($users[0]['total'] ?? 0));
        $this->assertSame(0, (int)($projects[0]['total'] ?? 0));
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

    private function createUnitOfWork(ClientRegistry $registry): UnitOfWork
    {
        $mapperRegistry = new MapperRegistry([
            User::class => fn(SessionContext $context) => $this->createMapper($registry, $context),
        ]);

        $client = $registry->get('default');

        return new UnitOfWork(
            $mapperRegistry,
            $client->getTransactionManager()
        );
    }

    private function createMapper(ClientRegistry $registry, SessionContext $context): object
    {
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user-projects.xml')
        );
        return $registryClass::create($registry, $context);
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
}
