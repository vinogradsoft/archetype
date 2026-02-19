<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUserKey;

use Archetype\Codegen\User\ExampleUser\User;

interface MultiUserKeyRepository
{
    public function insertUser(User $user, User $shadow, string $username, string $uuid): int;
}
