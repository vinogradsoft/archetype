<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleEmbeddableKeyCache;

interface PostCollectionEmbeddableKeyCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByOwner(int $tenantId, int $postId): array;

    public function findCommentById(int $id): ?Comment;

    public function updateComment(Comment $comment): int;

    public function deleteComment(Comment $comment): int;
}
