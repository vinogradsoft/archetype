<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserRawRepository
{
    /** @return array<int, array<string,mixed>> */
    public function listUsers(): array;
}
