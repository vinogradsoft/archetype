<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

final class Post
{
    private int $id;
    private string $title;
    private ?User $author = null;
    /** @var Comment[] */
    private array $comments = [];
}
