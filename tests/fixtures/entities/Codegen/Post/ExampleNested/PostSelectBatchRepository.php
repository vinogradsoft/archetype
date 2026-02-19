<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostSelectBatchRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return User[] */
    public function findUsersByIds(array $ids): array;
}
