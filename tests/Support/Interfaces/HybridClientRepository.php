<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Mapper;

#[Mapper('App\AttributeUsers', client: 'primary', xml: 'users.xml')]
interface HybridClientRepository extends ClientOverrideRepository
{
    public function countAll(): int;
}
