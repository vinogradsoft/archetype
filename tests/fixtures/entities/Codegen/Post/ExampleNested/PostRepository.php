<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;
}
