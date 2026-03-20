<?php
declare(strict_types=1);

namespace Archetype\Bench\NoCacheCollection;

interface NoCacheBenchCollectionRepository
{
    /** @return list<NoCacheBenchPost> */
    public function findPostsByUser(int $userId): array;

    /** @return list<NoCacheBenchComment> */
    public function findCommentsByPost(int $postId): array;
}
