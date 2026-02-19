<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser\Nullable;

use Archetype\Codegen\User\ExampleUser\User;

interface NullableRepository
{
    public function getUser(?int $id): ?User;
}
