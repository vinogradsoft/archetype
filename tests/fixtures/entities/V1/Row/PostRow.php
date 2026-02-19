<?php
declare(strict_types=1);

namespace Archetype\V1\Row;

final class PostRow
{
    private int $postId;
    private int $authorId;
    private string $text;
    private ?int $commentId;
    private ?string $commentText;
    private ?int $commentAuthorId;
}
