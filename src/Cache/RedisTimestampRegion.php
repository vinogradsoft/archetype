<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class RedisTimestampRegion extends RedisRegion implements TimestampRegion
{
    use TracksQueryInvalidations;
}
