<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleDynamicLookupCache;

interface PostCollectionDynamicLookupCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    public function findCommentById(int $id): ?Comment;

    public function updateComment(Comment $comment, array $fields): int;

    public function deleteComment(Comment $comment): int;
}
