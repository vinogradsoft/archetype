<?php

namespace Archetype\V1\Comment;

use Archetype\V1\User\User;
use Peacekeeper\Attribute\Rule;
use Peacekeeper\Rule\Safe;

class Comment
{

    #[Rule(Safe::class)]
    private int $id;
    #[Rule(Safe::class)]
    private User $author;
    #[Rule(Safe::class)]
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