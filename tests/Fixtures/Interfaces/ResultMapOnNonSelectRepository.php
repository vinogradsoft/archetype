<?php
declare(strict_types=1);

namespace Test\Fixtures\Interfaces;

use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\ResultMap;

#[Mapper(namespace: 'App\Bad')]
interface ResultMapOnNonSelectRepository
{
    #[Insert(sql: 'INSERT INTO users (name) VALUES (#{name})')]
    #[ResultMap(id: 'UserMap')]
    public function create(string $name): void;
}
