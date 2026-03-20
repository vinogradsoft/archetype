<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleBatchCollectionCache;

interface PostBatchCollectionCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    /** @return Comment[] */
    public function findCommentsByPosts(array $ids): array;

    public function getCommentById(int $id): ?Comment;
}
