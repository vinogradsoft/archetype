<?php

namespace Archetype\V1\Post;

use Archetype\Util\Collection;
use Archetype\V1\User\User;

class Post
{

    private int $id;
    private string $text;
    private Collection $comments;
    private User $author;

    public function toVarDump()
    {
        $r = function () {
            $g = $this->comments->getGenerator(function ($key, $value) {
                return $value;
            });
            $r = [];
            foreach ($g as $idx => $item) {
                $r[] = '#'.($idx + 1) . '<br> <b>comment id</b>: ' . $item->getId() . '<br>'
                    . ' <b>comment text</b>: ' . $item->getText(). '<br>'
                    . ' <b>comment author</b>: ' . $item->getAuthor()->getId();
            }
            return $r;
        };
        return implode('<br>', [
            '<b>Post id</b>: ' . $this->id,
            '<b>Post text</b>: ' . $this->text,
            '<b>Post author id</b>: ' . $this->author->getId(),
            '<b>Post comments</b>: <br>' . implode('<br>', $r()),
        ]);
    }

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