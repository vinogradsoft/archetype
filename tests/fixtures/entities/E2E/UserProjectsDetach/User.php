<?php
declare(strict_types=1);

namespace Archetype\E2E\UserProjectsDetach;

final class User
{
    public int $id;
    /** @var Project[] */
    public array $projects = [];
}
