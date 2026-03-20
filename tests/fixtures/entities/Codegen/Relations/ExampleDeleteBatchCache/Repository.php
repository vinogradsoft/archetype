<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleDeleteBatchCache;

interface Repository
{
    /** @return User[] */
    public function findUsers(int $firstId, int $secondId): array;

    /** @return Project[] */
    public function findProjectsByUser(int $userId): array;

    public function findProjectById(int $id): ?Project;

    public function deleteProjectsBatch(iterable $items): int;
}
