<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleReparentWriteMapWhereCache;

final class Comment
{
    private int $id;
    private int $postId;
    private int $oldPostId;
    private string $body;
}
