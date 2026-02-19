<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserForeachRepository
{
    /** @return array<int,User> */
    public function findByIds(array $ids, ?string $status): array;
}
