<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserForeachEmptyRepository
{
    /** @return array<int,User> */
    public function findByIdsOrFallback(array $ids, int $fallbackId): array;

    /** @return array<int,User> */
    public function findByIdsOrUser(array $ids, User $user): array;
}
