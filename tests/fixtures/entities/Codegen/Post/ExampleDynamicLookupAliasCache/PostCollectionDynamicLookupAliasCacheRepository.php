<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleDynamicLookupAliasCache;

interface PostCollectionDynamicLookupAliasCacheRepository
{
    /**
     * @return list<Post>
     */
    public function findPostsByUser(int $userId): array;

    /**
     * @return list<Comment>
     */
    public function findCommentsByPost(int $postId): array;

    /**
     * @return list<Comment>
     */
    public function findCommentById(int $id): array;

    public function updateComment(Comment $comment, array $fields = []): void;
}
