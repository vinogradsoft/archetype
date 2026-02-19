<?php
declare(strict_types=1);

namespace Archetype\Codegen\Trim\ExampleTrim;

interface Repository
{
    public function getUser(int $id): User;

    public function renameUser(int $id, string $email): int;
}
