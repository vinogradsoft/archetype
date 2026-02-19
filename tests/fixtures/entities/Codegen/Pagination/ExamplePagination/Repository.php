<?php
declare(strict_types=1);

namespace Archetype\Codegen\Pagination\ExamplePagination;

interface Repository
{
    /** @return User[] */
    public function findUsers(UserPage $page): array;
}
