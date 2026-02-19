<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostSelectBatchScalarRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return User[] */
    public function findUsersByIds(int $ids): array;
}
