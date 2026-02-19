<?php
declare(strict_types=1);

namespace Archetype\Codegen\Projection\ExampleProjection;

interface Repository
{
    /** @return UserStat[] */
    public function findUserStats(UserStatsProjection $projection): array;
}
