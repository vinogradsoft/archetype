<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleOrphanRemovalBatch;

interface Repository
{
    public function deleteProject(Project $project): int;

    public function deleteUser(User $user): int;

    public function deleteProjectsBatch(iterable $items): int;
}
