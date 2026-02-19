<?php
declare(strict_types=1);

namespace Archetype\Codegen\Types\ExampleTypes;

interface Repository
{
    public function getUser(int $id): User;
}
