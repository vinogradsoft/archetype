<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleLinkCache;

interface Repository
{
    public function findProjectsByUser(int $userId): array;

    public function insertUser(int $id): int;

    public function updateUser(int $id): int;

    public function deleteUser(int $id): int;

    public function linkUserProject(User $user, Project $project): int;

    public function unlinkUserProject(User $user, Project $project): int;

    public function unlinkUserProjects(User $user): int;
}
