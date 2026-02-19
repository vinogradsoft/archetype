<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostCollectionRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;
}
