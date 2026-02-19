<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOwnership;

interface Repository
{
    public function getUser(int $id): User;

    public function detachUserProjects(User $user, int $user_id): int;
}
