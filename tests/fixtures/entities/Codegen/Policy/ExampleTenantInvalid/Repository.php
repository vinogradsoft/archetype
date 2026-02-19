<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleTenantInvalid;

interface Repository
{
    /** @return array<int, array<string,mixed>> */
    public function findUsers(): array;
}
