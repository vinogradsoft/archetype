<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface TimestampRegion extends Region
{
    public function update(string $key): void;

    public function getTimestamp(string $key): ?int;
}
