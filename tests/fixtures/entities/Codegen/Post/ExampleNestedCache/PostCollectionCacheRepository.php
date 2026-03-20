<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNestedCache;

interface PostCollectionCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    public function findCommentById(int $id): ?Comment;

    public function updatePost(Post $post): int;

    public function deletePost(int $id): int;

    public function updateComment(Comment $comment): int;

    public function deleteComment(int $id): int;
}
