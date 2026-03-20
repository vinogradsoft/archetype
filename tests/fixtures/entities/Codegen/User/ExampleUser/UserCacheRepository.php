<?php
declare(strict_types=1);

namespace Archetype\Codegen\User\ExampleUser;

interface UserCacheRepository
{
    /** @return array<int, array<string,mixed>> */
    public function getUserCached(int $id): array;

    /** @return array<int, array<string,mixed>> */
    public function findUsersCached(?string $username): array;

    public function renameUser(int $id, string $username): int;

    public function renameUserWithoutEvict(int $id, string $username): int;

    public function renameUserListRegionOnly(int $id, string $username): int;
}
