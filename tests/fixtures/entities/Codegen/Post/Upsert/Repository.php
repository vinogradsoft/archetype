<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\Upsert;

interface Repository
{
    /** @return Post[] */
    public function posts(int $orgId): array;

    /** @return Comment[] */
    public function byPost(int $orgId, int $postId): array;

    public function byId(int $orgId, int $id): ?Comment;

    public function put(Comment $comment): bool;

    public function updateComment(Comment $comment): int;
}
