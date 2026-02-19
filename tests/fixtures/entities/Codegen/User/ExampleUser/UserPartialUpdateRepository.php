<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserPartialUpdateRepository
{
    public function updateUser(User $user, array $fields): void;
}
