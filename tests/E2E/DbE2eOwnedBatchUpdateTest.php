<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\Database\PdoClient;
use Archetype\E2E\UserProjects\Project;
use Archetype\E2E\UserProjects\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eOwnedBatchUpdateTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users';
    private const string PROJECT_TABLE = 'archetype_e2e_projects';

    private static ?string $registryClass = null;

    public function testOwnedBatchUpdateWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'));
    }

    public function testOwnedBatchUpdateWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'));
    }

    private function runScenario(ClientRegistry $registry): void
    {
        $this->resetTables($registry);

        $writer = $this->createMapper($registry);
        $maps = new MapperRegistry([User::class => $writer, Project::class => $writer], $writer->sessionContext());
        $db = $registry->get('default');
        self::assertInstanceOf(PdoClient::class, $db);
        $tx = $db->getTransactionManager();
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
        $updates = [];
        $db->setLogger(static function (string $kind, string $sql) use (&$updates): void {
            if ($kind === 'update') {
                $updates[] = $sql;
            }
        });
        $incomplete = new UnitOfWork(new MapperRegistry([User::class => $writer], $writer->sessionContext()), $tx);
        $incomplete->markDirty($user, ['email']);
        $failure = null;
        try {
            $incomplete->flush();
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        self::assertNotNull($failure);
        self::assertStringContainsString(Project::class, $failure->getMessage());
        self::assertSame([], $updates);
        $incomplete->clear();

        $uow->markDirty($user, ['email']);
        $uow->flush();
        $uow->flush();
        $db->setLogger(ServerDatabase::sqlLogger());
        self::assertCount(2, $updates);
        self::assertStringContainsString(self::USER_TABLE, $updates[0]);
        self::assertStringContainsString(self::PROJECT_TABLE, $updates[1]);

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
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user-projects.xml')
        );
        return $registryClass::create($registry, new SessionContext());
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
}
