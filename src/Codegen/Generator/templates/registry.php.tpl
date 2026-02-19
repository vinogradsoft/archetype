<?php
declare(strict_types=1);

namespace {{namespace}};

use Archetype\Database\ClientRegistry;

final class {{class}}
{
    public static function create(ClientRegistry $clientRegistry): {{mapperShort}}
    {
        $dataAccess = new {{dataAccessShort}}($clientRegistry);
        $objectConstructor = new {{objectConstructorShort}}();
        return new {{mapperShort}}($dataAccess, $objectConstructor);
    }
}
