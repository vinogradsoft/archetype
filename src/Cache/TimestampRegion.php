<?php
declare(strict_types=1);

namespace Archetype\Cache;

interface TimestampRegion extends Region
{
    /** Replace the query region's stamp even when two writes occur within the same second. */
    public function update(string $key): void;

    /** Opaque logical stamp for equality checks. Null means the stamp is absent. */
    public function getTimestamp(string $key): ?int;
}
