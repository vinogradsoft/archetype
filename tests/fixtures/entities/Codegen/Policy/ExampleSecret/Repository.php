<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSecret;

interface Repository
{
    public function getUser(int $id): User;

    public function selectByUser(User $user): array;
}
