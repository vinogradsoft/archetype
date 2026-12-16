<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserStreamRepository
{
    public function streamUsers(): iterable;

    public function streamManagedUsers(): iterable;

    public function streamUsernames(): iterable;

    public function listUsersReadOnly(): array;
}
