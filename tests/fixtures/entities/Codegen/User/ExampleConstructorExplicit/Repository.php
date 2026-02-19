<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleConstructorExplicit;

interface Repository
{
    /**
     * @return User[]
     */
    public function selectUsers(): array;
}
