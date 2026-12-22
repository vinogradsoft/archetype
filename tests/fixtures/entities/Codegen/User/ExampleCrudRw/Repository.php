<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleCrudRw;

interface Repository
{
    public function insertUser(User $user): int;

    public function updateUser(User $user): int;

    public function updateVisibleUser(User $user): int;

    public function deleteUser(int $id): int;

    public function deleteBatch(array $users): int;

    public function queryUser(int $id): ?User;

    public function getVisibleUser(int $id): ?User;

    public function getUser(int $id): User;
}
