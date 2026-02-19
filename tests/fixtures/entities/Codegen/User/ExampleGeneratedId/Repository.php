<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleGeneratedId;

interface Repository
{
    public function insertUser(User $user): int;

    public function updateUser(User $user): int;

    public function deleteUser(User $user): int;
}
