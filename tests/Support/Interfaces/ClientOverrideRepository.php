<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Multi', client: 'primary')]
interface ClientOverrideRepository
{
    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}')]
    public function getByIdDefault(int $id): array;

    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}', client: 'replica')]
    public function getByIdReplica(int $id): array;
}
