<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDetachLookupCache;

interface Repository
{
    /** @return User[] */
    public function findUsers(int $id): array;

    /** @return Project[] */
    public function findProjectsByUser(int $userId): array;

    public function findProjectById(int $id): ?Project;

    public function detachProjectByLookup(Project $project): int;

    public function detachProjectsBatch(iterable $items): int;
}
