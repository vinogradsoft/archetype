<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleWriteMapCache;

interface PostCollectionWriteMapCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    public function insertComment(Comment $comment): int;

    public function updateComment(Comment $comment): int;

    public function deleteComment(Comment $comment): int;
}
