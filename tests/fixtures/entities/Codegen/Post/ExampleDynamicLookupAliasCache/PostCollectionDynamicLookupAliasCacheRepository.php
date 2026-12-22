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

    public function findCommentById(int $id): ?Comment;

    public function updateComment(Comment $comment, array $fields = []): void;
}
