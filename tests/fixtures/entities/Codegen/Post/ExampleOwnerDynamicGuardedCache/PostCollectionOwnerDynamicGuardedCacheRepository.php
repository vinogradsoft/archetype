<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleOwnerDynamicGuardedCache;

interface PostCollectionOwnerDynamicGuardedCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsBySlug(string $postSlug): array;

    public function updatePost(Post $post, array $fields): int;
}
