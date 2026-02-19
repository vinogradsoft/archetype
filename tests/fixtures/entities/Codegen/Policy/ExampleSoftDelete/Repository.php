<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExampleSoftDelete;

interface Repository
{
    /** @return User[] */
    public function findUsers(bool $withDeleted): array;

    /** @return User[] */
    public function findUsersForTenant(int $tenantId, bool $withDeleted): array;

    /** @return User[] */
    public function findUsersForScope(Scope $scope, bool $withDeleted): array;

    /** @return User[] */
    public function findUsersNoSoftDelete(): array;

    /** @return User[] */
    public function findUsersNoGlobalFilter(): array;
}
