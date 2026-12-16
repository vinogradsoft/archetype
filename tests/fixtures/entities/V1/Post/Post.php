<?php
declare(strict_types=1);

namespace Archetype\V1\Post;

use Archetype\Util\Collection;
use Archetype\V1\User\User;

class Post
{

    private int $id;
    private string $text;
    private Collection $comments;
    private User $author;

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

    /**
     * @return Collection
     */
    public function getComments(): Collection
    {
        return $this->comments;
    }

}
