<?php
declare(strict_types=1);

namespace Archetype\Codegen\Bulk\ExampleBulk;

interface Repository
{
    public function upsertUserPg(int $id, string $email, string $name): int;

    public function upsertUserMySql(int $id, string $email, string $name): bool;

    public function updateUsersBulk(array $users, int $tenantId): int;

    public function deleteUsersBulk(array $users): int;
}

