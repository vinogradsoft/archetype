<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Dynamic')]
interface TextParamRepository
{
    #[Select(sql: 'SELECT * FROM ${tableName} WHERE id = #{id}')]
    public function getById(string $tableName, int $id): array;
}
