<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostSelectRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    public function findUserById(int $id): User;
}
