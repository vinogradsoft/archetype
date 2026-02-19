<?php
declare(strict_types=1);

namespace Archetype\E2E\UserProjects;

final class User
{
    public int $id;
    public string $email;
    /** @var Project[] */
    public array $projects = [];
}
