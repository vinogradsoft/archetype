<?php
declare(strict_types=1);

namespace Archetype\Codegen\Criteria\ExampleCriteria;

interface Repository
{
    /** @return User[] */
    public function findUsers(UserCriteria $criteria): array;
}
