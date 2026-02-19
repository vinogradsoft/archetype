<?php
declare(strict_types=1);

namespace Archetype\V0\Post;

final class Post
{
    private int $id;
    private int $userId;
    private string $title;
    private string $body;
    private string $createdAt;

    public function getId(): int
    {
        return $this->id;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getCreatedAt(): string
    {
        return $this->createdAt;
    }
}
