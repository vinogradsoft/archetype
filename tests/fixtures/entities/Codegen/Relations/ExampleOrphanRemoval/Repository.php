<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOrphanRemoval;

interface Repository
{
    public function deleteProject(Project $project): int;

    public function deleteUser(User $user): int;
}
