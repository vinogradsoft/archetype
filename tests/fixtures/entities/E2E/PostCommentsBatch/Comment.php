<?php
declare(strict_types=1);

namespace Archetype\E2E\PostCommentsBatch;

final class Comment
{
    public int $id;
    public int $postId;
    public int $userId;
    public string $body;
    public ?User $author = null;
}
