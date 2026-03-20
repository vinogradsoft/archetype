<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleLazyCollectionCache;

interface PostLazyCollectionCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;
}
