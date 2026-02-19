<?php
declare(strict_types=1);

namespace Archetype\V0\User;

interface Repository
{
    public function getUser(int $id): User;

    /** @return array<int,User> */
    public function findUsers(?string $email, ?string $username): array;

    /** @return array<int,\Archetype\V0\Post\Post> */
    public function findPostsByUser(int $userId): array;

    public function insertUser(string $username, string $email): int;

    public function updateUserEmail(int $id, string $email): int;

    public function deleteUser(int $id): int;
}
