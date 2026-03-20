<?php
declare(strict_types=1);

namespace Archetype\Bench\CacheCollection;

interface CacheBenchCollectionRepository
{
    /** @return list<CacheBenchPost> */
    public function findPostsByUser(int $userId): array;

    /** @return list<CacheBenchComment> */
    public function findCommentsByPost(int $postId): array;
}
