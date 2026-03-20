<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleTargetSelectCollectionCache;

interface PostTargetSelectCollectionCacheRepository
{
    /**
     * @return list<Post>
     */
    public function findPostsByUser(int $userId): array;

    /**
     * @return list<Comment>
     */
    public function findCommentsByPost(int $postId): array;

    public function findCommentById(int $id): ?Comment;

    public function findUserById(int $id): ?User;
}
