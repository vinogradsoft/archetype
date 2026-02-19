<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOrphanRemovalByOwnerInvalid;

interface Repository
{
    public function deleteUser(User $user): int;

    public function deleteProjectsByUserId(Project $project): int;

    public function deleteProjectsByTenant(int $tenantId): int;
}
