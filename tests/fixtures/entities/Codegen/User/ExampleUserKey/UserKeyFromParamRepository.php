<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUserKey;

use Archetype\Codegen\User\ExampleUser\User;

interface UserKeyFromParamRepository
{
    public function insertUser(User $user, string $username, string $uuid): string;
}
