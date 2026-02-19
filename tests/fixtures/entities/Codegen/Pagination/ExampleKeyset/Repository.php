<?php
declare(strict_types=1);

namespace Archetype\Codegen\Pagination\ExampleKeyset;

interface Repository
{
    /** @return User[] */
    public function findUsers(UserKeyset $page): array;
}
