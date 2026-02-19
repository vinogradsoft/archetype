<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleConstructor;

final class User
{
    private int $id;
    private string $name;
    private string $email;

    public function __construct(int $id, string $name)
    {
        $this->id = $id;
        $this->name = $name;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }
}
