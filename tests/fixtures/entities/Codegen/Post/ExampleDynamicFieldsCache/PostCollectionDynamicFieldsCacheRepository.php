<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleDynamicFieldsCache;

interface PostCollectionDynamicFieldsCacheRepository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return Comment[] */
    public function findCommentsByPost(int $postId): array;

    public function findCommentById(int $id): ?Comment;

    public function updateComment(Comment $comment, array $fields): int;
}
