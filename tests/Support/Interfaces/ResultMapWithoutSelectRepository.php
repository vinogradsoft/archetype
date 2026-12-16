<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;

#[Mapper(namespace: 'App\Bad2')]
interface ResultMapWithoutSelectRepository
{
    #[ResultMap(id: 'UserMap')]
    public function badMethod(): object;
}
