<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOrphanRemovalByOwner;

interface Repository
{
    public function deleteUser(User $user): int;

    public function deleteProjectsByUserId(int $id): int;
}
