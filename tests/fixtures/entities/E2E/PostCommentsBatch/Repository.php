<?php
declare(strict_types=1);

namespace Archetype\E2E\PostCommentsBatch;

interface Repository
{
    /** @return Post[] */
    public function findPostsByUser(int $userId): array;

    /** @return User[] */
    public function findUsersByIds(array $ids): array;
}
