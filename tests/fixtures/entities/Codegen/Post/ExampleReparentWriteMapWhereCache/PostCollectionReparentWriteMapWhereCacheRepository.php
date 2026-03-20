<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleReparentWriteMapWhereCache;

interface PostCollectionReparentWriteMapWhereCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    public function updateComment(Comment $comment): int;
}
