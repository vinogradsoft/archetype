<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserDynamicRepository
{
    /** @return array<int,User> */
    public function findUsers(?string $username, ?string $uuid): array;

    /** @return array<int,User> */
    public function findByStatus(string $status): array;

    public function updateUser(int $id, ?string $username, ?string $uuid): int;
}
