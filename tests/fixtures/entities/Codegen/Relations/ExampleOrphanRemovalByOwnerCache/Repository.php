<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerCache;

interface Repository
{
    public function findProjectsByUser(int $userId): array;

    public function deleteUser(User $user): int;

    public function deleteProjectsByUserId(int $id): int;
}
