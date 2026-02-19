<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSoftDeleteInvalid;

interface Repository
{
    /** @return User[] */
    public function findUsers(int $withDeleted): array;
}
