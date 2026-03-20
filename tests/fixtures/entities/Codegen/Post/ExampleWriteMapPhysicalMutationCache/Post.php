<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleWriteMapPhysicalMutationCache;

final class Post
{
    public int $id = 0;
    public string $title = '';

    /** @var list<Comment> */
    public array $comments = [];
}
