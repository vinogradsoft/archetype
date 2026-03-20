<?php
declare(strict_types=1);

namespace Test\Fixtures\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;

#[Mapper(namespace: 'App\Bad2')]
interface ResultMapWithoutSelectRepository
{
    #[ResultMap(id: 'UserMap')]
    public function badMethod(): object;
}
