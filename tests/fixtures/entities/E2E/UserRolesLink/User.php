<?php
declare(strict_types=1);

namespace Archetype\E2E\UserRolesLink;

final class User
{
    public int $id;
    public string $email;
    /** @var Role[] */
    public array $roles = [];
}
