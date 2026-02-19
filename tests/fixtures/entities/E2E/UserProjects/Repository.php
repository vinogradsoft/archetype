<?php
declare(strict_types=1);

namespace Archetype\E2E\UserProjects;

interface Repository
{
    public function getUser(int $id): User;

    public function insertUser(User $user): void;

    public function updateUser(User $user, array $fields): void;

    public function deleteUser(int $id): void;

    public function insertProject(Project $project): void;

    public function insertProjectsBatch(iterable $items): void;

    public function deleteProjectsBatch(iterable $items): void;

    public function updateProjectsBatch(iterable $items): void;
}
