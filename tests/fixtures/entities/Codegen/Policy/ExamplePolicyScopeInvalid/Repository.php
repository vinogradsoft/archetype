<?php
declare(strict_types=1);

namespace Archetype\Codegen\Policy\ExamplePolicyScopeInvalid;

interface Repository
{
    /** @return User[] */
    public function findUsersUnknown(int $tenantId): array;

    /** @return User[] */
    public function findUsersWrongType(int $scope): array;
}

