<?php
declare(strict_types=1);

namespace App\User;

final class User
{
    public function __construct(
        private int $id,
        private string $email
    ) {
    }

    public function id(): int
    {
        return $this->id;
    }

    public function email(): string
    {
        return $this->email;
    }
}
