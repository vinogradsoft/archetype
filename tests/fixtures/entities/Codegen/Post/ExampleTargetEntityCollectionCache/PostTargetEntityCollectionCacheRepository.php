<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleTargetEntityCollectionCache;

interface PostTargetEntityCollectionCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    public function getCommentById(int $id): ?Comment;
}
