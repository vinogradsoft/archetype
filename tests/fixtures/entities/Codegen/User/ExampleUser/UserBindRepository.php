<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserBindRepository
{
    /** @return User[] */
    public function findUsers(string $username): array;
}
