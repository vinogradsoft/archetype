<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleWriteMapObjectWhereCache;

final class Comment
{
    public int|string|null $id = null;
    public int|string|null $postId = null;
    public int|string|null $oldPostId = null;
    public ?string $body = null;
}
