<?php
declare(strict_types=1);

namespace Archetype\Mapper;

interface IdentityMapAware
{
    public function setIdentityMap(SharedIdentityMap $identityMap): void;
}
