<?php
declare(strict_types=1);

namespace Archetype\V0\User;

final class User
{
    private int $id;
    private string $username;
    private string $email;
    private string $createdAt;
    /** @var array<int,\Archetype\V0\Post\Post> */
    private array $posts = [];

    public function getId(): int
    {
        return $this->id;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getCreatedAt(): string
    {
        return $this->createdAt;
    }

    /** @return array<int,\Archetype\V0\Post\Post> */
    public function getPosts(): array
    {
        return $this->posts;
    }
}
