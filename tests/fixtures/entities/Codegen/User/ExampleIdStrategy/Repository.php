<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleIdStrategy;

interface Repository
{
    public function getUser(int $id): User;
}
