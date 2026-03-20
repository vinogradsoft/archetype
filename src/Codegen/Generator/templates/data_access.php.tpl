<?php
declare(strict_types=1);

namespace {{namespace}};

use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\L2CacheLogger;
use Archetype\Database\ClientRegistry;

final class {{class}}
{
    public function __construct(
        private readonly ClientRegistry $clientRegistry,
        private readonly ?L2CacheFactory $l2CacheFactory = null,
        private readonly ?L2CacheLogger $l2CacheLogger = null,
    ) {}

{{body}}
}
