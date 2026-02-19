<?php
declare(strict_types=1);

namespace Archetype\E2E\PostCommentsBatch;

final class Post
{
    public int $id;
    public int $userId;
    public string $title;
    /** @var Comment[] */
    public array $comments = [];
}
