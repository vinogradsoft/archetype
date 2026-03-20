<?php
declare(strict_types=1);

namespace Archetype\Bench\NoCache;

interface NoCacheBenchUserRepository
{
    public function insertUser(NoCacheBenchUser $user): int;

    public function updateUser(NoCacheBenchUser $user): int;

    public function deleteUser(int $id): int;

    public function getUser(int $id): NoCacheBenchUser;
}
