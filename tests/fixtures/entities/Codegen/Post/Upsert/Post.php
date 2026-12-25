<?php
declare(strict_types=1);

namespace Archetype\Codegen\Post\Upsert;

final class Post
{
    public int $orgId;
    public int $id;

    /** @var Comment[] */
    public array $comments = [];
}
