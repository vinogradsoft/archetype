<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleTenantInvalidType;

interface Repository
{
    /** @return array<int, array<string,mixed>> */
    public function findUsers(array $tenantId): array;
}
