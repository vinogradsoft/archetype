<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface InvalidForeachRepository
{
    public function findByIds(string $ids): array;
}
