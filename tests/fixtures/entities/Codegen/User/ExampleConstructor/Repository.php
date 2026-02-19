<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleConstructor;

interface Repository
{
    /**
     * @return User[]
     */
    public function selectUsers(): array;
}
