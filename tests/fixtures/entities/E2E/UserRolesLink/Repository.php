<?php
declare(strict_types=1);

namespace Archetype\E2E\UserRolesLink;

interface Repository
{
    public function getUser(int $id): User;

    public function insertUser(User $user): void;

    public function updateUser(User $user, array $fields): void;

    public function deleteUser(int $id): void;

    public function linkUserRole(User $user, Role $role): void;

    public function unlinkUserRole(User $user, Role $role): void;

    public function unlinkUserRoles(User $user): void;
}
