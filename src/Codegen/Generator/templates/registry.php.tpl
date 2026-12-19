<?php
declare(strict_types=1);

namespace {{namespace}};

use Archetype\Cache\L2CacheFactory;
use Archetype\Cache\L2CacheLogger;
use Archetype\Database\ClientRegistryInterface;

final class {{class}}
{
    public static function create(
        ClientRegistryInterface $clientRegistry,
        ?L2CacheFactory $l2CacheFactory = null,
        ?L2CacheLogger $l2CacheLogger = null,
    ): {{mapperShort}}
    {
        $dataAccess = new {{dataAccessShort}}($clientRegistry, $l2CacheFactory, $l2CacheLogger);
        $objectConstructor = new {{objectConstructorShort}}();
        return new {{mapperShort}}($dataAccess, $objectConstructor{{mapperCtorArgPass}});
    }
}
