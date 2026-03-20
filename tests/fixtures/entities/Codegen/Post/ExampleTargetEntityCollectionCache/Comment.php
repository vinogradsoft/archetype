<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleTargetEntityCollectionCache;

final class Comment
{
    public int|string|null $id = null;
    public int|string|null $postId = null;
    public ?string $body = null;
}
