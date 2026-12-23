<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\Upsert;

final class Comment
{
    public int $orgId;
    public int $id;
    public ?int $postId;
    public string $body;
}
