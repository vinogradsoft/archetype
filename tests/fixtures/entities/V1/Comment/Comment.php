<?php
declare(strict_types=1);

namespace Archetype\V1\Comment;

use Archetype\V1\User\User;

class Comment
{

    private int $id;
    private User $author;
    private string $text;

    /**
     * @return int
     */
    public function getId(): int
    {
        return $this->id;
    }

    /**
     * @return User
     */
    public function getAuthor(): User
    {
        return $this->author;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return $this->text;
    }

}
