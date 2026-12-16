<?php
declare(strict_types=1);

namespace Archetype\E2E\User;

interface Repository
{
    public function getUser(int $id): User;

    public function streamFlags(): ?iterable;

    public function streamValues(string $value, bool $repeat): iterable;

    public function streamMissing(): iterable;

    public function repeatedValue(string $value): array;

    public function conditionalValue(string $value, bool $repeat): array;

    public function insertUser(User $user): void;

    public function updateUser(User $user, array $fields): void;

    public function deleteUser(int $id): void;
}
