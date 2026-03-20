<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleTargetEntityCollectionCache;

final class Post
{
    public int|string|null $id = null;
    public ?string $title = null;

    /** @var array<int, Comment> */
    public array $comments = [];
}
