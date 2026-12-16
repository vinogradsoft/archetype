<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleLazyCollectionCache;

final class Post
{
    public int $id;
    public string $title;
    /** @var \ArrayObject<int, Comment> */
    public \ArrayObject $comments;
}
