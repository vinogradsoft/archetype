<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleReparentWriteMapWhereCache;

final class Post
{
    private int $id;
    private string $title;
    /** @var list<Comment> */
    private array $comments = [];
}
