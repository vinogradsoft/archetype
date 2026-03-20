<?php
declare(strict_types=1);

namespace Test\Fixtures\Interfaces;

use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;

#[Mapper(namespace: 'App\Stats')]
interface ScalarReturnRepository
{
    #[Select(sql: 'SELECT COUNT(*) FROM users')]
    public function countUsers(): int;

    #[Select(sql: 'SELECT EXISTS(SELECT 1 FROM users WHERE id = #{id})')]
    public function userExists(int $id): bool;

    #[Select(sql: 'SELECT name FROM users WHERE id = #{id}')]
    public function getUserName(int $id): string;
}
