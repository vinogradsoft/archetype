<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSecretInvalid;

interface Repository
{
    public function getUser(int $id): User;
}
