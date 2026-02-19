<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserReturningObjectCollectionRepository
{
    /** @return iterable<User> */
    public function insertUser(string $username, string $uuid): iterable;
}
