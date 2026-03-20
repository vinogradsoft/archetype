<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface ConcurrentRegion extends Region
{
    public function lock(string $key): Lock;

    public function unlock(string $key, Lock $lock): void;
}
