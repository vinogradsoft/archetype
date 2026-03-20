<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleWriteMapPhysicalMutationCache;

final class Comment
{
    public int $id = 0;
    public int $postId = 0;
    public string $body = '';
}
