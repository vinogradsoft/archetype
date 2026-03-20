<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\ExampleEmbeddableKeyCache;

final class Post
{
    private int $id;
    private int $tenantId;
    private string $title;
    /** @var list<Comment> */
    private array $comments = [];
}
