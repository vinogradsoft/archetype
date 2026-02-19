<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDetach;

interface Repository
{
    public function detachUserProjects(User $user, int $user_id): int;

    public function detachUserProject(User $user, Project $project): int;

    public function deleteUser(int $id): int;
}
