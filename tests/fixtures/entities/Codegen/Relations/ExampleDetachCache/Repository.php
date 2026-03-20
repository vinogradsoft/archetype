<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDetachCache;

interface Repository
{
    /** @return Project[] */
    public function findProjectsByUser(int $userId): array;

    public function detachUserProjects(User $user, int $user_id): int;

    public function detachUserProject(User $user, Project $project): int;

    public function deleteUser(int $id): int;
}
