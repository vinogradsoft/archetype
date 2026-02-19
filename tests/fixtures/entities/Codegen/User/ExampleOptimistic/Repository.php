<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleOptimistic;

interface Repository
{
    public function updateUser(User $user): int;
}
