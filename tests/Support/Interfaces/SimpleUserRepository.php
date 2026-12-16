<?php
declare(strict_types=1);

namespace Test\Support\Interfaces;

use Archetype\Mapping\Delete;
use Archetype\Mapping\Insert;
use Archetype\Mapping\Mapper;
use Archetype\Mapping\Select;
use Archetype\Mapping\Update;

#[Mapper(namespace: 'App\User')]
interface SimpleUserRepository
{
    #[Select(sql: 'SELECT * FROM users WHERE id = #{id}')]
    public function getById(int $id): array;

    #[Select(
        sql: 'SELECT id FROM users WHERE email = #{email}',
        resultType: 'int',
    )]
    public function findByEmail(string $email): ?int;

    #[Insert(sql: 'INSERT INTO users (name, email) VALUES (#{name}, #{email})')]
    public function create(string $name, string $email): void;

    #[Update(sql: 'UPDATE users SET name = #{name} WHERE id = #{id}')]
    public function updateName(int $id, string $name): void;

    #[Delete(sql: 'DELETE FROM users WHERE id = #{id}')]
    public function delete(int $id): void;

    public function customMethod(): void;
}
