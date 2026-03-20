<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleWriteMapPhysicalMutationCache;

interface PostCollectionWriteMapPhysicalMutationCacheRepository
{
    /**
     * @return list<Post>
     */
    public function findPostsByUser(int $userId): array;

    /**
     * @return list<Comment>
     */
    public function findCommentsByPost(int $postId): array;

    public function updateComment(Comment $comment): void;
}
