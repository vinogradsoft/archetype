<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserForeachMapRepository
{
    /** @return array<int,User> */
    public function findByPairs(array $pairs): array;
}
