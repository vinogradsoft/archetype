<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleNested;

final class Comment
{
    private int $id;
    private string $body;
    private ?User $author = null;
}
