<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

interface PostSelectInvalidRepository
{
    /** @return Post[] */
    public function findPosts(): array;

    public function findUserByIdAndStatus(int $id, string $status): User;

    public function findCommentIds(int $postId): int;
}
