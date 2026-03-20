<?php
declare(strict_types=1);

namespace Archetype\Bench\Cache;

interface CacheBenchUserRepository
{
    public function insertUser(CacheBenchUser $user): int;

    public function updateUser(CacheBenchUser $user): int;

    public function deleteUser(int $id): int;

    public function getUser(int $id): CacheBenchUser;
}
