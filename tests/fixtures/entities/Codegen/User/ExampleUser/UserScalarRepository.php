<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserScalarRepository
{
    public function countUsers(): int;

    /** @return int[] */
    public function listUserIds(): array;
}
