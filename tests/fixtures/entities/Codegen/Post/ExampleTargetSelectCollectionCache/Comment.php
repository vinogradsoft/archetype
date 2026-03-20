<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleTargetSelectCollectionCache;

final class Comment
{
    public int|string|null $id = null;
    public int|string|null $postId = null;
    public int|string|null $userId = null;
    public ?string $body = null;
    public ?User $author = null;
}
