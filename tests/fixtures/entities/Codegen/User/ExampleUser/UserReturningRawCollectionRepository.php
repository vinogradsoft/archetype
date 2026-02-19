<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserReturningRawCollectionRepository
{
    /** @return iterable<array<string,mixed>> */
    public function insertUser(string $username, string $uuid): iterable;
}
