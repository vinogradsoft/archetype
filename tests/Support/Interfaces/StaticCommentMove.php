<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Codegen\Post\ExampleDynamicLookupCache\Comment;

interface StaticCommentMove
{
    public function findPostsByUser(int $userId): array;
    public function findCommentsByPost(int $postId): array;
    public function findCommentById(int $id): ?Comment;
    public function updateComment(Comment $comment): int;
    public function deleteComment(Comment $comment): int;
}
