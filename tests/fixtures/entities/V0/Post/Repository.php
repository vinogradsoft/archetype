<?php
declare(strict_types=1);

namespace Archetype\V0\Post;

interface Repository
{
    public function getPost(int $id): Post;

    /** @return array<int,Post> */
    public function getPostsByUser(int $userId): array;

    /** @return array<int,Post> */
    public function getPostsByIds(array $ids): array;

    public function insertPost(int $userId, string $title, string $body): int;

    public function deletePost(int $id): int;
}
