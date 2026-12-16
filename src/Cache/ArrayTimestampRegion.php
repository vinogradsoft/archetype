<?php
declare(strict_types=1);

namespace Archetype\Cache;

final class ArrayTimestampRegion extends ArrayRegion implements TimestampRegion
{
    use TracksQueryInvalidations;
}
