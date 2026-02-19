<?php
declare(strict_types=1);

namespace App\User;

interface UserRepository
{
    public function getUser(int $id): User;

    public function insertUser(User $user): void;
}
