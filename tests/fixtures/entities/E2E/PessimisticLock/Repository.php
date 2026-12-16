<?php
declare(strict_types=1);

namespace Archetype\E2E\PessimisticLock;

use Archetype\Policy\PolicyScopeProvider;

interface Repository
{
    public function getUser(int $id): array;
    public function getActive(int $id): array;
    public function getPostgresExpression(int $id): array;
    public function getMysqlExpression(?int $id): array;
    public function getNowait(int $id): array;
    public function nextAvailable(?int $id): array;
    public function share(int $id): array;
    public function shareNowait(int $id): array;
    public function shareAvailable(): array;
    public function find(int $id): ?User;
    public function findForUpdate(int $id): ?User;
    /** @return User[] */
    public function pageForShare(PolicyScopeProvider $scope, UserCriteria $criteria, UserPage $page): array;
    /** @return iterable<User> */
    public function streamForUpdate(): iterable;
    public function detachedForUpdate(int $id): ?User;
    public function rename(User $user): void;
}
