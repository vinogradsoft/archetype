<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserSingleRepository
{
    public function getUser(int $id): User;
}
