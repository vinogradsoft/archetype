<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleOwnerWriteMapCache;

interface PostCollectionOwnerWriteMapCacheRepository
{
    /**
     * @return list<Post>
     */
    public function findPostsByUser(int $userId): array;

    /**
     * @return list<Comment>
     */
    public function findCommentsBySlug(string $postSlug): array;

    public function updatePost(Post $post): void;
}
