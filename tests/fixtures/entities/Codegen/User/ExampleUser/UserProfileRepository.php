<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserProfileRepository
{
    public function getUser(int $id): User;

    public function insertUser(string $username, string $uuid): int;

    public function renameUser(int $id, string $username): int;

    public function deleteUser(int $id): int;
}
