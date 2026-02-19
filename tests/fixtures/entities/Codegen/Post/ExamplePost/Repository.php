<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExamplePost;

interface Repository
{
    public function getPost(int $id): Post;

    /** @return Post[] */
    public function getPostsByUser(int $userId): array;

    public function insertPost(int $userId, string $title, string $body): int;

    public function updatePost(int $id, string $title, string $body): int;

    public function deletePost(int $id): int;
}
