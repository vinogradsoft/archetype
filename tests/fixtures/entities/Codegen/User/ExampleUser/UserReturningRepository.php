<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserReturningRepository
{
    public function insertUser(string $username, string $uuid): User;
}
