<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleTenant;

interface Repository
{
    /** @return array<int, array<string,mixed>> */
    public function findUsers(int $tenantId): array;

    /** @return array<int, array<string,mixed>> */
    public function findUsersNoTenant(): array;

    public function insertUser(int $id, string $email, int $tenantId): int;

    public function renameUser(int $id, string $email, int $tenantId): int;

    public function deleteUser(int $id, int $tenantId): int;
}

