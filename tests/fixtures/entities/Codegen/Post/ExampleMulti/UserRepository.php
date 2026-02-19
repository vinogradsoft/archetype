<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleMulti;

interface UserRepository
{
    public function getUser(int $id): User;
}
