<?php
declare(strict_types=1);

namespace Archetype\Database;

interface StatementCacheStatsProvider
{
    /**
     * @return array{
     *   enabled:bool,
     *   capacity:int,
     *   size:int,
     *   hits:int,
     *   misses:int,
     *   evictions:int,
     *   hitRatio:float
     * }
     */
    public function statementCacheStats(): array;
}

