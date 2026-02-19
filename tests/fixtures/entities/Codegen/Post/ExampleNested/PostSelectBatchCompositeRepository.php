<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostSelectBatchCompositeRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    public function findUserByIdAndTenant(int $id, int $tenantId): User;

    /** @return User[] */
    public function findUsersByIdAndTenant(array $keys): array;
}
