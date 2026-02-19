<?php
declare(strict_types=1);

namespace Archetype\Codegen\Bulk\ExampleBulkInvalid;

interface Repository
{
    public function updateUsersBulk(array $users): int;
}

