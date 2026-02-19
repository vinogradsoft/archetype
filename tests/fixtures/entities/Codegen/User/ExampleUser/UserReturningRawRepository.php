<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserReturningRawRepository
{
    /** @return array<string,mixed> */
    public function insertUser(string $username, string $uuid): array;
}
