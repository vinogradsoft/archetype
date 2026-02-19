<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface InvalidRepository
{
    public function getUser(int|string $id): User;
}
