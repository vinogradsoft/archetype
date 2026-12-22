<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\E2E\UserProjectsDetach\Project;
use Archetype\E2E\UserProjectsDetach\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eOwnedBatchDetachTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users_detach';
    private const string PROJECT_TABLE = 'archetype_e2e_projects_detach';
    private const string LINK_TABLE = 'archetype_e2e_user_projects_detach';

    private static ?string $registryClass = null;

    public function testOwnedBatchDetachWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'));
    }

    public function testOwnedBatchDetachWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'));
    }

    private function runScenario(ClientRegistry $registry): void
    {
        $this->resetTables($registry);

        $client = $registry->get('default');
        $client->update('INSERT INTO ' . self::USER_TABLE . ' (id) VALUES (12)');
        $client->update('INSERT INTO ' . self::PROJECT_TABLE . ' (id, user_id) VALUES (120, 12), (121, 12)');
        $client->update('INSERT INTO ' . self::LINK_TABLE . ' (user_id, project_id) VALUES (12, 120), (12, 121)');

        $user = $this->makeUser(12, [
            $this->makeProject(120, 12),
            $this->makeProject(121, 12),
        ]);

        $uow = $this->createUnitOfWork($registry);
        $uow->remove($user);
        $uow->flush();

        $users = $client->select('SELECT COUNT(*) AS total FROM ' . self::USER_TABLE);
        $projects = $client->select('SELECT COUNT(*) AS total FROM ' . self::PROJECT_TABLE);
        $links = $client->select('SELECT COUNT(*) AS total FROM ' . self::LINK_TABLE);

        $this->assertSame(0, (int)($users[0]['total'] ?? 0));
        $this->assertSame(2, (int)($projects[0]['total'] ?? 0));
        $this->assertSame(0, (int)($links[0]['total'] ?? 0));
    }

    private function resetTables(ClientRegistry $registry): void
    {
        $client = $registry->get('default');
        $client->update('DROP TABLE IF EXISTS ' . self::LINK_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::PROJECT_TABLE);
        $client->update('DROP TABLE IF EXISTS ' . self::USER_TABLE);
        $client->update(
            'CREATE TABLE ' . self::USER_TABLE . ' (id INTEGER PRIMARY KEY)'
        );
        $client->update(
            'CREATE TABLE ' . self::PROJECT_TABLE . ' (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL)'
        );
        $client->update(
            'CREATE TABLE ' . self::LINK_TABLE . ' (user_id INTEGER NOT NULL, project_id INTEGER NOT NULL)'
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
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user-projects-detach-batch.xml')
        );
        return $registryClass::create($registry, $context);
    }

    private function makeUser(int $id, array $projects): User
    {
        $user = new User();
        $user->id = $id;
        $user->projects = $projects;
        return $user;
    }

    private function makeProject(int $id, int $userId): Project
    {
        $project = new Project();
        $project->id = $id;
        $project->userId = $userId;
        return $project;
    }
}
