<?php
declare(strict_types=1);

namespace Archetype\Codegen\Allowlist\ExampleAllowlist;

interface Repository
{
    public function updateUser(User $user, array $fields): void;
}
