<?php
declare(strict_types=1);

namespace Test\E2E;

use Archetype\Database\ClientRegistry;
use Archetype\E2E\UserRolesLink\Role;
use Archetype\E2E\UserRolesLink\User;
use Archetype\Mapper\MapperRegistry;
use Archetype\Mapper\SessionContext;
use Archetype\Mapper\UnitOfWork;
use PHPUnit\Framework\TestCase;
use Test\Support\GeneratedClasses;
use Test\Support\ProjectRoot;
use Test\Support\ServerDatabase;

final class DbE2eLinkTest extends TestCase
{
    private const string USER_TABLE = 'archetype_e2e_users';
    private const string ROLE_TABLE = 'archetype_e2e_roles';
    private const string LINK_TABLE = 'archetype_e2e_user_roles';

    private static ?string $registryClass = null;

    public function testLinkWithPostgres(): void
    {
        $this->runScenario(ServerDatabase::registry('pgsql'));
    }

    public function testLinkWithMySql(): void
    {
        $this->runScenario(ServerDatabase::registry('mysql'));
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

    private function createMapper(ClientRegistry $registry, SessionContext $context = new SessionContext()): object
    {
        $registryClass = self::$registryClass ??= GeneratedClasses::loadXml(
            ProjectRoot::path('tests/fixtures/xml/e2e/e2e-user-roles-link.xml')
        );
        return $registryClass::create($registry, $context);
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
}
