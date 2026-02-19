<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExamplePropertyMap;

interface Repository
{
    public function selectByUser(User $user): array;
}
