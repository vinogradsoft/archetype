<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleOwnerDynamicLookupCache;

interface PostCollectionOwnerDynamicLookupCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsBySlug(string $postSlug): array;

    public function findPostById(int $id): ?Post;

    public function updatePost(Post $post, array $fields): int;
}
