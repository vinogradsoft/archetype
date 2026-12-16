<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class MemcachedTimestampRegion extends MemcachedRegion implements TimestampRegion
{
    use TracksQueryInvalidations;
}
