<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleConstructorExplicit;

final class User
{
    private int $id;
    private string $email;

    public function __construct(int $userId, string $email)
    {
        $this->id = $userId;
        $this->email = $email;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }
}
