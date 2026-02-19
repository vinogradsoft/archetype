<?php
declare(strict_types=1);

namespace Archetype\E2E\CriteriaPagination;

interface Repository
{
    /** @return User[] */
    public function findByCriteria(UserCriteria $criteria): array;

    /** @return User[] */
    public function findByPage(UserPage $page): array;
}
