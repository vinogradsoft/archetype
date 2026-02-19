<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleResultMap;

interface Repository
{
    public function getUser(int $id): User;
}
