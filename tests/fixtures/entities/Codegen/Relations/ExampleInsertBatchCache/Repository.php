<?php
declare(strict_types=1);

namespace Archetype\Codegen\Relations\ExampleInsertBatchCache;

interface Repository
{
    /** @return User[] */
    public function findUsers(int $id): array;

    /** @return Project[] */
    public function findProjectsByUser(int $userId): array;

    public function insertProjectsBatch(iterable &$items): int;
}
