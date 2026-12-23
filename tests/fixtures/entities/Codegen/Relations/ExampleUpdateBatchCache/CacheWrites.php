<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleUpdateBatchCache;

interface CacheWrites
{
    /** @return User[] */
    public function users(): array;

    /** @return Project[] */
    public function projects(int $userId): array;

    public function project(int $id): ?Project;

    public function owner(int $id): ?int;

    public function insertUser(User $user): void;

    public function insertProject(Project $project): void;

    public function updateProject(Project $project, array $fields): int;

    public function moveProjects(iterable $items): int;

    public function deleteProject(int $id): int;

    public function deleteProjectsByUser(int $id): int;
}
