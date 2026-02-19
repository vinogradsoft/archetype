<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleOptimisticFields;

interface Repository
{
    public function updateUser(User $user, array $fields): int;
}
