<?php
declare(strict_types=1);

namespace Test\Fixtures\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Multi', client: 'primary')]
interface ClientOverrideRepository
{
    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}')]
    public function getByIdDefault(int $id): object;

    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}', client: 'replica')]
    public function getByIdReplica(int $id): object;
}
